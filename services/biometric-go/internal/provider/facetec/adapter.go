package facetec

import (
	"bytes"
	"context"
	"encoding/base64"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"strings"
	"time"

	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/config"
	bioerr "github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/errors"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/models"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/provider"
)

const (
	ProviderName    = "facetec"
	ReferenceFormat = "facetec-3d-facemap-v1"
)

// Adapter integrates the Go biometric orchestration backend with a self-hosted FaceTec Server Core
// (Java/Docker) via its documented REST API (/session-token, /enrollment-3d, /match-3d-3d, /liveness-3d, /match-3d-2d).
type Adapter struct {
	cfg        config.FaceTecConfig
	httpClient *http.Client
}

// NewAdapter creates a FaceTec Server REST integration adapter.
func NewAdapter(cfg config.FaceTecConfig, httpClient *http.Client) *Adapter {
	timeout := cfg.RequestTimeout
	if timeout <= 0 {
		timeout = 15 * time.Second
	}
	if httpClient == nil {
		httpClient = &http.Client{Timeout: timeout}
	}
	return &Adapter{cfg: cfg, httpClient: httpClient}
}

func (a *Adapter) Name() string {
	return ProviderName
}

// IsConfigured verifies that the server-side FaceTec endpoint and device key are provisioned.
func (a *Adapter) IsConfigured() bool {
	return a.cfg.ServerBaseURL != "" && a.cfg.DeviceKeyIdentifier != ""
}

// Capabilities exposes only non-secret client initialization capabilities.
func (a *Adapter) Capabilities() map[string]any {
	return map[string]any{
		"provider":                        ProviderName,
		"configured":                      a.IsConfigured(),
		"liveness_mode":                   "3d_facescan",
		"supported_platforms":             []string{"web_browser_sdk", "android_native_sdk", "ios_native_sdk"},
		"device_key_identifier":           a.cfg.DeviceKeyIdentifier,
		"public_face_scan_encryption_key": a.cfg.PublicFaceScanEncryptKey,
		"production_key_available":        a.cfg.ProductionKeyText != "",
		"min_match_level":                 a.cfg.MinMatchLevel,
	}
}

// CreateEnrollmentSession fetches a fresh FaceTec session token for 3D enrollment.
func (a *Adapter) CreateEnrollmentSession(ctx context.Context, userID, externalRefID, deviceID string) (*provider.ProviderSessionInit, error) {
	return a.createSession(ctx, "enroll", externalRefID)
}

// CreateVerificationSession fetches a fresh FaceTec session token for 3D re-verification.
func (a *Adapter) CreateVerificationSession(ctx context.Context, userID, externalRefID, deviceID string) (*provider.ProviderSessionInit, error) {
	return a.createSession(ctx, "verify", externalRefID)
}

func (a *Adapter) createSession(ctx context.Context, mode, externalRefID string) (*provider.ProviderSessionInit, error) {
	if !a.IsConfigured() {
		return nil, bioerr.WithMessage(
			bioerr.LivenessSessionCreationFailed,
			"FaceTec 3D Liveness is not yet provisioned on this server. Contact your administrator or use device verification.",
			"facetec server url or device key identifier missing",
			nil,
		)
	}

	var resp struct {
		SessionToken string `json:"sessionToken"`
		Success      *bool  `json:"success"`
		Error        bool   `json:"error"`
		ErrorMessage string `json:"errorMessage"`
	}
	if err := a.doJSON(ctx, http.MethodGet, "/session-token", "", nil, &resp); err != nil {
		return nil, mapTransportError(bioerr.LivenessSessionCreationFailed, "facetec /session-token failed", err)
	}
	if resp.Error || (resp.Success != nil && !*resp.Success) || strings.TrimSpace(resp.SessionToken) == "" {
		return nil, bioerr.New(bioerr.LivenessSessionCreationFailed, "facetec returned empty sessionToken: "+resp.ErrorMessage, nil)
	}

	return &provider.ProviderSessionInit{
		Provider:          ProviderName,
		ProviderSessionID: resp.SessionToken,
		ExternalRefID:     externalRefID,
		ClientPayload: map[string]any{
			"sdk":                             "facetec",
			"mode":                            mode,
			"session_token":                   resp.SessionToken,
			"device_key_identifier":           a.cfg.DeviceKeyIdentifier,
			"public_face_scan_encryption_key": a.cfg.PublicFaceScanEncryptKey,
			"production_key_text":             a.cfg.ProductionKeyText,
		},
	}, nil
}

// ValidateLivenessResult verifies genuine 3D liveness via FaceTec Server POST /liveness-3d.
// Static photographs without a genuine FaceTec 3D FaceScan blob are unconditionally rejected.
func (a *Adapter) ValidateLivenessResult(ctx context.Context, sub provider.LivenessSubmission) (*provider.LivenessResult, error) {
	if !a.IsConfigured() {
		return nil, bioerr.New(bioerr.LivenessSessionCreationFailed, "facetec not configured", nil)
	}
	if strings.TrimSpace(sub.FaceScanBase64) == "" {
		return nil, bioerr.WithMessage(
			bioerr.LivenessVerificationFailed,
			"A live 3D FaceScan is required. Static photographs cannot be used to prove liveness.",
			"missing FaceTec 3D faceScan blob",
			nil,
		)
	}

	reqBody := map[string]any{
		"faceScan":                  sub.FaceScanBase64,
		"auditTrailImage":           sub.AuditTrailImageBase64,
		"lowQualityAuditTrailImage": sub.LowQualityAuditBase64,
	}
	var resp struct {
		Success        bool   `json:"success"`
		WasProcessed   bool   `json:"wasProcessed"`
		LivenessProven bool   `json:"livenessProven"`
		ScanResultBlob string `json:"scanResultBlob"`
		Error          bool   `json:"error"`
		ErrorMessage   string `json:"errorMessage"`
		MetaData       struct {
			FaceScanLivenessStatus int `json:"faceScanLivenessStatus"`
		} `json:"metaData"`
	}
	if err := a.doJSON(ctx, http.MethodPost, "/liveness-3d", sub.ClientUserAgent, reqBody, &resp); err != nil {
		return nil, mapTransportError(bioerr.BackendVerificationError, "facetec /liveness-3d failed", err)
	}
	if resp.Error || !resp.WasProcessed {
		return nil, bioerr.New(bioerr.IncompleteCapture, "facetec liveness not processed: "+resp.ErrorMessage, nil)
	}
	if !resp.Success || !resp.LivenessProven {
		return nil, bioerr.New(bioerr.LivenessVerificationFailed, "facetec livenessProven=false", nil)
	}

	refBytes, _ := decodeOptionalBase64(sub.AuditTrailImageBase64)
	return &provider.LivenessResult{
		Evaluation: models.LivenessEvaluation{
			Passed:      true,
			Provider:    ProviderName,
			Status:      "LIVENESS_PROVEN",
			ReferenceID: sub.ExternalRefID,
		},
		ReferenceImageBytes: refBytes,
		ReferenceFormat:     ReferenceFormat,
		ProviderRefID:       sub.ExternalRefID,
		ScanResultBlob:      resp.ScanResultBlob,
	}, nil
}

// RetrieveReferenceImage returns the verified audit-trail image associated with a live FaceScan.
func (a *Adapter) RetrieveReferenceImage(ctx context.Context, sub provider.LivenessSubmission) ([]byte, error) {
	if strings.TrimSpace(sub.AuditTrailImageBase64) == "" {
		return nil, bioerr.New(bioerr.IncompleteCapture, "missing FaceTec auditTrailImage", nil)
	}
	raw, err := decodeOptionalBase64(sub.AuditTrailImageBase64)
	if err != nil || len(raw) < 128 {
		return nil, bioerr.New(bioerr.IncompleteCapture, "invalid FaceTec auditTrailImage payload", err)
	}
	return raw, nil
}

// CompleteEnrollment performs official FaceTec 3D Enrollment (POST /enrollment-3d) creating
// a 3D FaceMap bound to externalDatabaseRefID after verifying 3D Liveness, and optionally
// verifies consistency against reviewed reference samples via POST /match-3d-2d.
func (a *Adapter) CompleteEnrollment(ctx context.Context, sub provider.LivenessSubmission) (*provider.EnrollmentCommitResult, error) {
	if !a.IsConfigured() {
		return nil, bioerr.New(bioerr.LivenessSessionCreationFailed, "facetec not configured", nil)
	}
	if strings.TrimSpace(sub.FaceScanBase64) == "" {
		return nil, bioerr.WithMessage(
			bioerr.LivenessVerificationFailed,
			"A live 3D FaceScan is required for enrollment. Static review photographs cannot verify liveness.",
			"enrollment missing FaceTec faceScan blob",
			nil,
		)
	}
	if strings.TrimSpace(sub.ExternalRefID) == "" {
		return nil, bioerr.New(bioerr.LivenessSessionMismatch, "missing externalDatabaseRefID", nil)
	}

	reqBody := map[string]any{
		"externalDatabaseRefID":     sub.ExternalRefID,
		"faceScan":                  sub.FaceScanBase64,
		"auditTrailImage":           sub.AuditTrailImageBase64,
		"lowQualityAuditTrailImage": sub.LowQualityAuditBase64,
	}
	var resp struct {
		Success        bool   `json:"success"`
		WasProcessed   bool   `json:"wasProcessed"`
		LivenessProven bool   `json:"livenessProven"`
		ScanResultBlob string `json:"scanResultBlob"`
		Error          bool   `json:"error"`
		ErrorMessage   string `json:"errorMessage"`
	}
	if err := a.doJSON(ctx, http.MethodPost, "/enrollment-3d", sub.ClientUserAgent, reqBody, &resp); err != nil {
		return nil, mapTransportError(bioerr.BackendVerificationError, "facetec /enrollment-3d failed", err)
	}
	if resp.Error || !resp.WasProcessed {
		return nil, bioerr.New(bioerr.IncompleteCapture, "facetec enrollment-3d not processed: "+resp.ErrorMessage, nil)
	}
	if !resp.Success || !resp.LivenessProven {
		return nil, bioerr.New(bioerr.LivenessVerificationFailed, "facetec enrollment-3d livenessProven=false", nil)
	}

	// Independently cross-check the enrolled 3D FaceMap against reviewed sample images when supplied,
	// preventing sample/session substitution between review and live liveness.
	matchEval := models.MatchEvaluation{
		Evaluated:   false,
		Passed:      true,
		Provider:    ProviderName,
		Threshold:   float64(a.cfg.MinMatchLevel),
		ReferenceID: sub.ExternalRefID,
	}
	if len(sub.SampleImagesBase64) > 0 {
		minLevel := a.cfg.MinMatchLevel
		weakest := 15
		for idx, sampleB64 := range sub.SampleImagesBase64 {
			matchReq := map[string]any{
				"externalDatabaseRefID": sub.ExternalRefID,
				"image":                 stripDataURI(sampleB64),
				"minMatchLevel":         minLevel,
			}
			var matchResp struct {
				Success      bool   `json:"success"`
				WasProcessed bool   `json:"wasProcessed"`
				MatchLevel   int    `json:"matchLevel"`
				Error        bool   `json:"error"`
				ErrorMessage string `json:"errorMessage"`
			}
			if err := a.doJSON(ctx, http.MethodPost, "/match-3d-2d", sub.ClientUserAgent, matchReq, &matchResp); err != nil {
				return nil, mapTransportError(bioerr.BackendVerificationError, fmt.Sprintf("facetec /match-3d-2d sample %d failed", idx), err)
			}
			if matchResp.Error || !matchResp.WasProcessed || !matchResp.Success || matchResp.MatchLevel < minLevel {
				return nil, bioerr.New(bioerr.FaceMatchFailed, fmt.Sprintf("enrollment sample %d failed 3D:2D consistency match (level=%d < %d)", idx, matchResp.MatchLevel, minLevel), nil)
			}
			if matchResp.MatchLevel < weakest {
				weakest = matchResp.MatchLevel
			}
		}
		matchEval.Evaluated = true
		matchEval.Passed = true
		matchEval.MatchLevel = weakest
	}

	// Persist opaque FaceTec reference metadata encrypted at rest (3D FaceMap lives in FaceTec Server DB).
	refPayload, _ := json.Marshal(map[string]any{
		"provider":                ProviderName,
		"external_database_ref_id": sub.ExternalRefID,
		"format":                  ReferenceFormat,
		"min_match_level":         a.cfg.MinMatchLevel,
	})

	return &provider.EnrollmentCommitResult{
		ExternalRefID:       sub.ExternalRefID,
		ReferenceFormat:     ReferenceFormat,
		EncryptedPayloadRaw: refPayload,
		Liveness: models.LivenessEvaluation{
			Passed:      true,
			Provider:    ProviderName,
			Status:      "LIVENESS_PROVEN",
			ReferenceID: sub.ExternalRefID,
		},
		Match:          matchEval,
		ScanResultBlob: resp.ScanResultBlob,
	}, nil
}

// MatchRegisteredFace verifies both live 3D liveness and 3D:3D biometric identity matching
// against the enrolled 3D FaceMap using FaceTec Server POST /match-3d-3d.
func (a *Adapter) MatchRegisteredFace(ctx context.Context, sub provider.LivenessSubmission, _ []byte) (*provider.MatchResult, error) {
	if !a.IsConfigured() {
		return nil, bioerr.New(bioerr.LivenessSessionCreationFailed, "facetec not configured", nil)
	}
	if strings.TrimSpace(sub.FaceScanBase64) == "" {
		return nil, bioerr.WithMessage(
			bioerr.LivenessVerificationFailed,
			"A live 3D FaceScan is required to verify your identity.",
			"match-3d-3d missing faceScan blob",
			nil,
		)
	}
	if strings.TrimSpace(sub.ExternalRefID) == "" {
		return nil, bioerr.New(bioerr.LivenessSessionMismatch, "missing enrolled externalDatabaseRefID", nil)
	}

	reqBody := map[string]any{
		"externalDatabaseRefID":     sub.ExternalRefID,
		"faceScan":                  sub.FaceScanBase64,
		"auditTrailImage":           sub.AuditTrailImageBase64,
		"lowQualityAuditTrailImage": sub.LowQualityAuditBase64,
		"minMatchLevel":             a.cfg.MinMatchLevel,
	}
	var resp struct {
		Success        bool   `json:"success"`
		WasProcessed   bool   `json:"wasProcessed"`
		LivenessProven bool   `json:"livenessProven"`
		MatchLevel     int    `json:"matchLevel"`
		ScanResultBlob string `json:"scanResultBlob"`
		Error          bool   `json:"error"`
		ErrorMessage   string `json:"errorMessage"`
	}
	if err := a.doJSON(ctx, http.MethodPost, "/match-3d-3d", sub.ClientUserAgent, reqBody, &resp); err != nil {
		return nil, mapTransportError(bioerr.BackendVerificationError, "facetec /match-3d-3d failed", err)
	}
	if resp.Error || !resp.WasProcessed {
		return nil, bioerr.New(bioerr.IncompleteCapture, "facetec match-3d-3d not processed: "+resp.ErrorMessage, nil)
	}
	if !resp.LivenessProven {
		return nil, bioerr.New(bioerr.LivenessVerificationFailed, "facetec match-3d-3d livenessProven=false", nil)
	}
	if !resp.Success || resp.MatchLevel < a.cfg.MinMatchLevel {
		return &provider.MatchResult{
			Evaluation: models.MatchEvaluation{
				Evaluated:   true,
				Passed:      false,
				Provider:    ProviderName,
				MatchLevel:  resp.MatchLevel,
				Threshold:   float64(a.cfg.MinMatchLevel),
				ReferenceID: sub.ExternalRefID,
			},
			ScanResultBlob: resp.ScanResultBlob,
		}, bioerr.New(bioerr.FaceMatchFailed, fmt.Sprintf("facetec matchLevel=%d below threshold=%d", resp.MatchLevel, a.cfg.MinMatchLevel), nil)
	}

	return &provider.MatchResult{
		Evaluation: models.MatchEvaluation{
			Evaluated:   true,
			Passed:      true,
			Provider:    ProviderName,
			MatchLevel:  resp.MatchLevel,
			Threshold:   float64(a.cfg.MinMatchLevel),
			ReferenceID: sub.ExternalRefID,
		},
		ScanResultBlob: resp.ScanResultBlob,
	}, nil
}

// CancelVerificationSession marks the client session cancelled (FaceTec session tokens expire automatically).
func (a *Adapter) CancelVerificationSession(_ context.Context, _ string) error {
	return nil
}

// RevokeBiometricEnrollment removes the user's enrolled 3D FaceMap from FaceTec Server storage.
func (a *Adapter) RevokeBiometricEnrollment(ctx context.Context, externalRefID string) error {
	if !a.IsConfigured() || strings.TrimSpace(externalRefID) == "" {
		return nil
	}
	reqBody := map[string]any{"externalDatabaseRefID": externalRefID}
	var resp struct {
		Success bool `json:"success"`
	}
	// Best-effort call against FaceTec Server deletion endpoint; treat 404 as already deleted.
	if err := a.doJSON(ctx, http.MethodPost, "/3d-db/delete", "", reqBody, &resp); err != nil {
		var statusErr *httpStatusError
		if errors.As(err, &statusErr) && statusErr.Status == http.StatusNotFound {
			return nil
		}
		return bioerr.New(bioerr.BiometricStorageFailed, "facetec enrollment revocation failed", err)
	}
	return nil
}

type httpStatusError struct {
	Status int
	Body   string
}

func (e *httpStatusError) Error() string {
	return fmt.Sprintf("facetec http %d: %s", e.Status, e.Body)
}

func (a *Adapter) doJSON(ctx context.Context, method, path, clientUA string, payload any, out any) error {
	var bodyReader io.Reader
	if payload != nil {
		raw, err := json.Marshal(payload)
		if err != nil {
			return err
		}
		bodyReader = bytes.NewReader(raw)
	}
	req, err := http.NewRequestWithContext(ctx, method, a.cfg.ServerBaseURL+path, bodyReader)
	if err != nil {
		return err
	}
	req.Header.Set("Accept", "application/json")
	if payload != nil {
		req.Header.Set("Content-Type", "application/json")
	}
	req.Header.Set("X-Device-Key", a.cfg.DeviceKeyIdentifier)
	if a.cfg.ServerAPIKey != "" {
		req.Header.Set("X-Server-Key", a.cfg.ServerAPIKey)
	}
	if strings.TrimSpace(clientUA) != "" {
		req.Header.Set("X-User-Agent", strings.TrimSpace(clientUA))
	} else {
		req.Header.Set("X-User-Agent", "facetec|sdk|go-orchestrator|1.0")
	}

	res, err := a.httpClient.Do(req)
	if err != nil {
		return err
	}
	defer res.Body.Close()

	rawResp, err := io.ReadAll(io.LimitReader(res.Body, 4*1024*1024))
	if err != nil {
		return err
	}
	if res.StatusCode < 200 || res.StatusCode >= 300 {
		return &httpStatusError{Status: res.StatusCode, Body: truncate(string(rawResp), 256)}
	}
	if out != nil && len(rawResp) > 0 {
		if err := json.Unmarshal(rawResp, out); err != nil {
			return fmt.Errorf("invalid facetec json: %w", err)
		}
	}
	return nil
}

func mapTransportError(fallback bioerr.Code, msg string, err error) *bioerr.Error {
	if errors.Is(err, context.DeadlineExceeded) || strings.Contains(strings.ToLower(err.Error()), "timeout") {
		return bioerr.New(bioerr.LivenessNetworkTimeout, msg, err)
	}
	return bioerr.New(fallback, msg, err)
}

func stripDataURI(b64 string) string {
	if idx := strings.Index(b64, ","); idx != -1 && strings.HasPrefix(b64[:idx], "data:image/") {
		return b64[idx+1:]
	}
	return strings.TrimSpace(b64)
}

func decodeOptionalBase64(raw string) ([]byte, error) {
	cleaned := stripDataURI(raw)
	if cleaned == "" {
		return nil, nil
	}
	return base64.StdEncoding.DecodeString(cleaned)
}

func truncate(s string, max int) string {
	if len(s) <= max {
		return s
	}
	return s[:max]
}
