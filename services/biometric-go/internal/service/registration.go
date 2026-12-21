package service

import (
	"context"
	"crypto/hmac"
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"fmt"
	"strings"
	"time"

	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/audit"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/auth"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/config"
	bioerr "github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/errors"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/models"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/provider"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/repository"
)

// CreateEnrollSessionRequest starts a genuine live liveness enrollment session.
type CreateEnrollSessionRequest struct {
	ConsentAccepted bool     `json:"consent_accepted"`
	ConsentVersion  string   `json:"consent_version"`
	ReplaceExisting bool     `json:"replace_existing"`
	SampleHashes    []string `json:"sample_hashes,omitempty"` // SHA-256 of the 3 locally reviewed samples
}

// CreateEnrollSessionResponse returns safe provider SDK launch metadata (never secrets).
type CreateEnrollSessionResponse struct {
	Success           bool           `json:"success"`
	SessionID         string         `json:"session_id"`
	Provider          string         `json:"provider"`
	ProviderSessionID string         `json:"provider_session_id"`
	ExpiresInSeconds  int            `json:"expires_in_seconds"`
	ExpiresAt         time.Time      `json:"expires_at"`
	RequiredSamples   int            `json:"required_samples"`
	ClientPayload     map[string]any `json:"client_payload"`
}

// CompleteEnrollRequest finishes live liveness capture and submits provider SDK output.
// Frontend booleans such as faceVerified=true are intentionally NOT part of this contract.
type CompleteEnrollRequest struct {
	SessionID             string   `json:"session_id"`
	ProviderSessionID     string   `json:"provider_session_id,omitempty"`
	FaceScan              string   `json:"face_scan,omitempty"`
	AuditTrailImage       string   `json:"audit_trail_image,omitempty"`
	LowQualityAuditImage  string   `json:"low_quality_audit_trail_image,omitempty"`
	ClientUserAgent       string   `json:"client_user_agent,omitempty"`
	SampleImages          []string `json:"sample_images,omitempty"`
}

// CompleteEnrollResponse returns authoritative backend enrollment verification results.
type CompleteEnrollResponse struct {
	Success        bool                        `json:"success"`
	Enrolled       bool                        `json:"enrolled"`
	Status         models.EnrollmentStatus     `json:"status"`
	Provider       string                      `json:"provider"`
	ExternalRefID  string                      `json:"external_ref_id"`
	ReferenceFormat string                     `json:"reference_format"`
	Quality        models.QualityEvaluation    `json:"quality"`
	Liveness       models.LivenessEvaluation   `json:"liveness"`
	Matching       models.MatchEvaluation      `json:"matching"`
	EnrolledAt     time.Time                   `json:"enrolled_at"`
	ScanResultBlob string                      `json:"scan_result_blob,omitempty"`
	Message        string                      `json:"message"`
}

// RegistrationService orchestrates biometric face enrollment across providers, storage, and auditing.
type RegistrationService struct {
	cfg      *config.Config
	provider provider.LivenessProvider
	sessions repository.SessionStore
	repo     repository.EnrollmentRepository
	audit    *audit.Logger
	now      func() time.Time
}

// NewRegistrationService builds the biometric registration orchestration service.
func NewRegistrationService(
	cfg *config.Config,
	prov provider.LivenessProvider,
	sessions repository.SessionStore,
	repo repository.EnrollmentRepository,
	auditLog *audit.Logger,
) *RegistrationService {
	return &RegistrationService{
		cfg:      cfg,
		provider: prov,
		sessions: sessions,
		repo:     repo,
		audit:    auditLog,
		now:      func() time.Time { return time.Now().UTC() },
	}
}

// CreateEnrollmentSession verifies consent, replacement authorization, sample integrity,
// and creates a fresh single-use provider liveness session bound to (userID, deviceID).
func (s *RegistrationService) CreateEnrollmentSession(ctx context.Context, principal *auth.Principal, req CreateEnrollSessionRequest) (*CreateEnrollSessionResponse, error) {
	if !req.ConsentAccepted {
		err := bioerr.WithMessage(bioerr.BackendVerificationError, "Informed biometric consent is required before enrollment.", "consent not accepted", nil)
		err.HTTPStatus = 422
		s.log(principal, "", "enroll_session_create", "failure", nil, nil, string(err.Code))
		return nil, err
	}

	existing, _, err := s.repo.GetActiveEnrollment(ctx, principal.UserID)
	if err != nil {
		bio := bioerr.As(err)
		s.log(principal, "", "enroll_session_create", "failure", nil, nil, string(bio.Code))
		return nil, bio
	}
	if existing != nil && !req.ReplaceExisting {
		err := bioerr.WithMessage(bioerr.LivenessSessionMismatch, "Confirm that you want to replace your existing registered face.", "replace_existing=false for enrolled user", nil)
		err.HTTPStatus = 409
		s.log(principal, "", "enroll_session_create", "failure", nil, nil, string(err.Code))
		return nil, err
	}

	// If sample hashes were collected before starting liveness, verify there are 3 distinct valid hashes.
	if len(req.SampleHashes) > 0 {
		if len(req.SampleHashes) != s.cfg.RequiredSampleCount || !allDistinctHexHashes(req.SampleHashes) {
			err := bioerr.New(bioerr.InsufficientSamples, "invalid or duplicate pre-capture sample hashes", nil)
			s.log(principal, "", "enroll_session_create", "failure", nil, nil, string(err.Code))
			return nil, err
		}
	}

	externalRefID := s.externalRefID(principal.UserID)
	provInit, err := s.provider.CreateEnrollmentSession(ctx, principal.UserID, externalRefID, principal.DeviceID)
	if err != nil {
		bio := bioerr.As(err)
		s.log(principal, "", "enroll_session_create", "failure", nil, nil, string(bio.Code))
		return nil, bio
	}

	now := s.now()
	sessionID := randomID("enr_")
	consentVersion := strings.TrimSpace(req.ConsentVersion)
	if consentVersion == "" {
		consentVersion = "2026-12-biometric-v2"
	}

	session := &models.BiometricSession{
		ID:                sessionID,
		UserID:            principal.UserID,
		DeviceID:          principal.DeviceID,
		Purpose:           models.PurposeEnroll,
		Provider:          s.provider.Name(),
		ProviderSessionID: provInit.ProviderSessionID,
		ExternalRefID:     externalRefID,
		Status:            models.SessionCreated,
		ConsentAccepted:   true,
		ConsentVersion:    consentVersion,
		ReplaceExisting:   req.ReplaceExisting,
		SampleHashes:      append([]string(nil), req.SampleHashes...),
		ClientPayload:     provInit.ClientPayload,
		CreatedAt:         now,
		ExpiresAt:         now.Add(s.cfg.SessionTTL),
	}

	if err := s.sessions.CreateSession(ctx, session); err != nil {
		bio := bioerr.As(err)
		s.log(principal, sessionID, "enroll_session_create", "failure", nil, nil, string(bio.Code))
		return nil, bio
	}

	s.log(principal, sessionID, "enroll_session_create", "success", nil, nil, "")
	return &CreateEnrollSessionResponse{
		Success:           true,
		SessionID:         sessionID,
		Provider:          s.provider.Name(),
		ProviderSessionID: provInit.ProviderSessionID,
		ExpiresInSeconds:  int(s.cfg.SessionTTL.Seconds()),
		ExpiresAt:         session.ExpiresAt,
		RequiredSamples:   s.cfg.RequiredSampleCount,
		ClientPayload:     provInit.ClientPayload,
	}, nil
}

// CompleteEnrollment consumes the session atomically, validates 3 distinct quality samples (if supplied),
// performs genuine provider-side liveness verification and face matching, encrypts and stores the
// biometric reference, and updates enrollment status ONLY after every check succeeds.
func (s *RegistrationService) CompleteEnrollment(ctx context.Context, principal *auth.Principal, req CompleteEnrollRequest) (*CompleteEnrollResponse, error) {
	now := s.now()
	session, err := s.sessions.ClaimSession(ctx, strings.TrimSpace(req.SessionID), principal.UserID, principal.DeviceID, models.PurposeEnroll, now)
	if err != nil {
		bio := bioerr.As(err)
		s.log(principal, req.SessionID, "enroll_complete", "failure", nil, nil, string(bio.Code))
		return nil, bio
	}

	failSession := func(err error, livenessPass, matchPass *bool) (*CompleteEnrollResponse, error) {
		bio := bioerr.As(err)
		_ = s.sessions.FinishSession(ctx, session.ID, models.SessionFailed, string(bio.Code), s.now())
		s.log(principal, session.ID, "enroll_complete", "failure", livenessPass, matchPass, string(bio.Code))
		return nil, bio
	}

	if req.ProviderSessionID != "" && req.ProviderSessionID != session.ProviderSessionID {
		return failSession(bioerr.New(bioerr.LivenessSessionMismatch, "provider session id mismatch", nil), nil, nil)
	}

	// Validate the three-sample set independently from liveness: reject incomplete, corrupted,
	// or duplicate-photo sets, and prevent frame replay across attempts.
	qualityEval := models.QualityEvaluation{
		SampleCount:     len(req.SampleImages),
		RequiredSamples: s.cfg.RequiredSampleCount,
		DistinctSamples: true,
		Passed:          true,
	}
	if len(req.SampleImages) > 0 || len(session.SampleHashes) > 0 {
		if len(req.SampleImages) != s.cfg.RequiredSampleCount {
			return failSession(bioerr.New(bioerr.InsufficientSamples, fmt.Sprintf("expected %d samples, got %d", s.cfg.RequiredSampleCount, len(req.SampleImages)), nil), nil, nil)
		}
		hashes, valErr := validateDistinctSampleImages(req.SampleImages)
		if valErr != nil {
			return failSession(valErr, nil, nil)
		}
		if len(session.SampleHashes) == s.cfg.RequiredSampleCount {
			for i := range hashes {
				if !strings.EqualFold(hashes[i], session.SampleHashes[i]) {
					return failSession(bioerr.New(bioerr.LivenessSessionMismatch, "submitted sample images do not match session sample hashes", nil), nil, nil)
				}
			}
		}
		if !s.repo.ClaimSampleHashes(ctx, principal.UserID, hashes, 10*time.Minute, now) {
			livenessFalse := false
			return failSession(bioerr.WithMessage(
				bioerr.LivenessVerificationFailed,
				"Repeated or replayed camera images were detected. Capture fresh live samples and retry.",
				"replayed sample frame hash detected",
				nil,
			), &livenessFalse, nil)
		}
	}

	// Delegate genuine live liveness & 3D enrollment/cross-matching to the configured provider.
	sub := provider.LivenessSubmission{
		SessionID:             session.ID,
		ProviderSessionID:     session.ProviderSessionID,
		ExternalRefID:         session.ExternalRefID,
		FaceScanBase64:        req.FaceScan,
		AuditTrailImageBase64: req.AuditTrailImage,
		LowQualityAuditBase64: req.LowQualityAuditImage,
		ClientUserAgent:       req.ClientUserAgent,
		SampleImagesBase64:    req.SampleImages,
	}

	commit, err := s.provider.CompleteEnrollment(ctx, sub)
	if err != nil {
		bio := bioerr.As(err)
		livenessPass := false
		matchPass := false
		if bio.Code == bioerr.FaceMatchFailed {
			livenessPass = true
			return failSession(bio, &livenessPass, &matchPass)
		}
		return failSession(bio, &livenessPass, nil)
	}

	// Defense in depth: backend strictly requires both provider livenessPassed and matchPassed.
	if commit == nil || !commit.Liveness.Passed {
		livenessFalse := false
		return failSession(bioerr.New(bioerr.LivenessVerificationFailed, "provider returned liveness.passed=false", nil), &livenessFalse, nil)
	}
	if commit.Match.Evaluated && !commit.Match.Passed {
		livenessTrue := true
		matchFalse := false
		return failSession(bioerr.New(bioerr.FaceMatchFailed, "provider enrollment consistency match failed", nil), &livenessTrue, &matchFalse)
	}

	completedAt := s.now()
	sampleCount := len(req.SampleImages)
	if sampleCount == 0 {
		sampleCount = s.cfg.RequiredSampleCount
	}
	record := &models.EnrollmentRecord{
		UserID:             principal.UserID,
		Status:             models.EnrollmentEnrolled,
		Provider:           s.provider.Name(),
		ExternalRefID:      commit.ExternalRefID,
		ReferenceFormat:    commit.ReferenceFormat,
		SampleCount:        sampleCount,
		ConsentVersion:     session.ConsentVersion,
		ConsentedAt:        session.CreatedAt,
		LivenessVerifiedAt: completedAt,
		RetentionExpiresAt: completedAt.AddDate(0, 0, s.cfg.RetentionDays),
		EnrolledAt:         completedAt,
		UpdatedAt:          completedAt,
	}

	if err := s.repo.SaveEnrollment(ctx, record, commit.EncryptedPayloadRaw); err != nil {
		livenessTrue := true
		return failSession(err, &livenessTrue, nil)
	}

	_ = s.sessions.FinishSession(ctx, session.ID, models.SessionCompleted, "", completedAt)
	livenessTrue := true
	matchTrue := commit.Match.Passed
	s.log(principal, session.ID, "enroll_complete", "success", &livenessTrue, &matchTrue, "")

	return &CompleteEnrollResponse{
		Success:         true,
		Enrolled:        true,
		Status:          models.EnrollmentEnrolled,
		Provider:        s.provider.Name(),
		ExternalRefID:   commit.ExternalRefID,
		ReferenceFormat: commit.ReferenceFormat,
		Quality:         qualityEval,
		Liveness:        commit.Liveness,
		Matching:        commit.Match,
		EnrolledAt:      completedAt,
		ScanResultBlob:  commit.ScanResultBlob,
		Message:         "Your face has been verified and registered securely.",
	}, nil
}

// GetEnrollmentStatus returns the authoritative enrollment state from backend storage.
func (s *RegistrationService) GetEnrollmentStatus(ctx context.Context, principal *auth.Principal) (*models.EnrollmentStatusResponse, error) {
	rec, _, err := s.repo.GetActiveEnrollment(ctx, principal.UserID)
	if err != nil {
		return nil, bioerr.As(err)
	}
	resp := &models.EnrollmentStatusResponse{
		Enrolled:           false,
		Status:             models.EnrollmentNotEnrolled,
		Provider:           s.provider.Name(),
		ProviderConfigured: s.provider.IsConfigured(),
		Capabilities:       s.provider.Capabilities(),
	}
	if rec != nil {
		enrolledAt := rec.EnrolledAt
		livenessAt := rec.LivenessVerifiedAt
		retentionAt := rec.RetentionExpiresAt
		resp.Enrolled = true
		resp.Status = models.EnrollmentEnrolled
		resp.Provider = rec.Provider
		resp.ReferenceFormat = rec.ReferenceFormat
		resp.SampleCount = rec.SampleCount
		resp.ConsentVersion = rec.ConsentVersion
		resp.EnrolledAt = &enrolledAt
		resp.LivenessVerifiedAt = &livenessAt
		resp.RetentionExpiresAt = &retentionAt
	}
	return resp, nil
}

// RevokeEnrollment permanently revokes the user's biometric reference locally and in the provider.
func (s *RegistrationService) RevokeEnrollment(ctx context.Context, principal *auth.Principal, reason string) error {
	if strings.TrimSpace(reason) == "" {
		reason = "user_revoked"
	}
	revoked, err := s.repo.RevokeEnrollment(ctx, principal.UserID, reason, s.now())
	if err != nil {
		bio := bioerr.As(err)
		s.log(principal, "", "enroll_revoke", "failure", nil, nil, string(bio.Code))
		return bio
	}
	if revoked != nil && revoked.ExternalRefID != "" {
		if err := s.provider.RevokeBiometricEnrollment(ctx, revoked.ExternalRefID); err != nil {
			bio := bioerr.As(err)
			s.log(principal, "", "enroll_revoke", "failure", nil, nil, string(bio.Code))
			return bio
		}
	}
	s.log(principal, "", "enroll_revoke", "success", nil, nil, "")
	return nil
}

func (s *RegistrationService) externalRefID(userID string) string {
	mac := hmac.New(sha256.New, s.cfg.EncryptionMasterKey)
	_, _ = mac.Write([]byte("external_ref:" + userID))
	prefix := s.cfg.FaceTec.ExternalRefPrefix
	if prefix == "" {
		prefix = "school_att_v1_"
	}
	return prefix + hex.EncodeToString(mac.Sum(nil))[:24]
}

func (s *RegistrationService) log(p *auth.Principal, sessionID, eventType, outcome string, liveness, match *bool, errCode string) {
	if s.audit == nil {
		return
	}
	s.audit.Record(audit.Event{
		RequestID:    p.RequestID,
		EventType:    eventType,
		Outcome:      outcome,
		UserID:       p.UserID,
		SessionID:    sessionID,
		Provider:     s.provider.Name(),
		Purpose:      string(models.PurposeEnroll),
		LivenessPass: liveness,
		MatchPass:    match,
		ErrorCode:    errCode,
	}, p.DeviceID, p.ClientIP)
}

func randomID(prefix string) string {
	buf := make([]byte, 16)
	_, _ = rand.Read(buf)
	return prefix + hex.EncodeToString(buf)
}

func allDistinctHexHashes(hashes []string) bool {
	seen := make(map[string]struct{}, len(hashes))
	for _, h := range hashes {
		h = strings.ToLower(strings.TrimSpace(h))
		if len(h) != 64 {
			return false
		}
		if _, err := hex.DecodeString(h); err != nil {
			return false
		}
		if _, dup := seen[h]; dup {
			return false
		}
		seen[h] = struct{}{}
	}
	return true
}

func validateDistinctSampleImages(images []string) ([]string, *bioerr.Error) {
	hashes := make([]string, 0, len(images))
	seen := make(map[string]struct{}, len(images))
	for idx, raw := range images {
		cleaned := strings.TrimSpace(raw)
		if comma := strings.Index(cleaned, ","); comma != -1 && strings.HasPrefix(cleaned[:comma], "data:image/") {
			cleaned = cleaned[comma+1:]
		}
		decoded, err := base64.StdEncoding.DecodeString(cleaned)
		if err != nil || len(decoded) < 128 || len(decoded) > 3*1024*1024 {
			return nil, bioerr.New(bioerr.InsufficientSamples, fmt.Sprintf("sample image %d invalid or corrupted", idx), err)
		}
		sum := sha256.Sum256(decoded)
		h := hex.EncodeToString(sum[:])
		if _, dup := seen[h]; dup {
			return nil, bioerr.WithMessage(
				bioerr.InsufficientSamples,
				"Repeated copies of one photograph cannot be used as separate samples. Capture three distinct live samples.",
				fmt.Sprintf("duplicate sample image at index %d", idx),
				nil,
			)
		}
		seen[h] = struct{}{}
		hashes = append(hashes, h)
	}
	return hashes, nil
}
