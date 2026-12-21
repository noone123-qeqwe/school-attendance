package httpapi

import (
	"bytes"
	"context"
	"crypto/sha256"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strconv"
	"strings"
	"testing"
	"time"

	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/audit"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/auth"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/config"
	biocrypto "github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/crypto"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/models"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/provider"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/repository"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/service"
)

type mockProvider struct{}

func (m *mockProvider) Name() string        { return "facetec" }
func (m *mockProvider) IsConfigured() bool  { return true }
func (m *mockProvider) Capabilities() map[string]any {
	return map[string]any{"provider": "facetec", "configured": true}
}
func (m *mockProvider) CreateEnrollmentSession(_ context.Context, _, extRef, _ string) (*provider.ProviderSessionInit, error) {
	return &provider.ProviderSessionInit{Provider: "facetec", ProviderSessionID: "ft-1", ExternalRefID: extRef, ClientPayload: map[string]any{"session_token": "ft-1"}}, nil
}
func (m *mockProvider) CreateVerificationSession(_ context.Context, _, extRef, _ string) (*provider.ProviderSessionInit, error) {
	return &provider.ProviderSessionInit{Provider: "facetec", ProviderSessionID: "ft-2", ExternalRefID: extRef, ClientPayload: map[string]any{"session_token": "ft-2"}}, nil
}
func (m *mockProvider) ValidateLivenessResult(_ context.Context, _ provider.LivenessSubmission) (*provider.LivenessResult, error) {
	return &provider.LivenessResult{Evaluation: models.LivenessEvaluation{Passed: true, Provider: "facetec"}}, nil
}
func (m *mockProvider) RetrieveReferenceImage(_ context.Context, _ provider.LivenessSubmission) ([]byte, error) {
	return []byte(strings.Repeat("A", 200)), nil
}
func (m *mockProvider) CompleteEnrollment(_ context.Context, sub provider.LivenessSubmission) (*provider.EnrollmentCommitResult, error) {
	return &provider.EnrollmentCommitResult{
		ExternalRefID:       sub.ExternalRefID,
		ReferenceFormat:     "facetec-3d-facemap-v1",
		EncryptedPayloadRaw: []byte(strings.Repeat("Z", 200)),
		Liveness:            models.LivenessEvaluation{Passed: true, Provider: "facetec", Status: "LIVENESS_PROVEN"},
		Match:               models.MatchEvaluation{Evaluated: true, Passed: true, Provider: "facetec", MatchLevel: 10},
	}, nil
}
func (m *mockProvider) MatchRegisteredFace(_ context.Context, sub provider.LivenessSubmission, _ []byte) (*provider.MatchResult, error) {
	return &provider.MatchResult{Evaluation: models.MatchEvaluation{Evaluated: true, Passed: true, Provider: "facetec", MatchLevel: 11, ReferenceID: sub.ExternalRefID}}, nil
}
func (m *mockProvider) CancelVerificationSession(_ context.Context, _ string) error { return nil }
func (m *mockProvider) RevokeBiometricEnrollment(_ context.Context, _ string) error { return nil }

func signedReq(t *testing.T, secret, method, path, userID, deviceID, nonce string, payload any) *http.Request {
	t.Helper()
	var body []byte
	if payload != nil {
		body, _ = json.Marshal(payload)
	}
	req := httptest.NewRequest(method, path, bytes.NewReader(body))
	ts := strconv.FormatInt(time.Now().UTC().Unix(), 10)
	sig := auth.ComputeSignature([]byte(secret), method, path, ts, nonce, userID, deviceID, body)
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set(auth.HeaderTimestamp, ts)
	req.Header.Set(auth.HeaderNonce, nonce)
	req.Header.Set(auth.HeaderSignature, sig)
	req.Header.Set(auth.HeaderUserID, userID)
	req.Header.Set(auth.HeaderDeviceID, deviceID)
	return req
}

func TestRouter_AllSevenBiometricEndpointsAndRejectsFrontendBooleanSpoofing(t *testing.T) {
	secret := "test-internal-hmac-secret-32chars"
	key := sha256.Sum256([]byte("test-encryption-key-32-bytes-long!"))
	cfg := &config.Config{
		Provider:             config.ProviderFaceTec,
		InternalSharedSecret: secret,
		EncryptionMasterKey:  key[:],
		SessionTTL:           120 * time.Second,
		RetentionDays:        365,
		RequiredSampleCount:  3,
	}
	cipher, _ := biocrypto.NewCipher(key[:], "router-test")
	store := repository.NewMemoryStore(cipher)
	auditLog := audit.NewLogger("audit-secret", 50)
	prov := &mockProvider{}
	router := NewRouter(
		auth.NewService(secret, 60*time.Second),
		service.NewRegistrationService(cfg, prov, store, store, auditLog),
		service.NewVerificationService(cfg, prov, store, store, auditLog),
		prov,
	)

	// Unsigned request must be rejected with 401
	unauthRec := httptest.NewRecorder()
	router.ServeHTTP(unauthRec, httptest.NewRequest(http.MethodGet, "/api/biometrics/face/enroll/status", nil))
	if unauthRec.Code != http.StatusUnauthorized {
		t.Fatalf("expected 401 for unsigned request, got %d", unauthRec.Code)
	}

	// Unknown frontend boolean field (faceVerified: true) must be rejected by strict JSON decoding!
	spoofRec := httptest.NewRecorder()
	router.ServeHTTP(spoofRec, signedReq(t, secret, http.MethodPost, "/api/biometrics/face/enroll/complete", "7", "dev-7", "nonce-spoof-0000001", map[string]any{
		"session_id":   "enr_fake",
		"faceVerified": true,
	}))
	if spoofRec.Code != http.StatusBadRequest {
		t.Fatalf("expected 400 rejecting unknown faceVerified boolean, got %d body=%s", spoofRec.Code, spoofRec.Body.String())
	}

	// 1. POST /api/biometrics/face/enroll/session
	rec1 := httptest.NewRecorder()
	router.ServeHTTP(rec1, signedReq(t, secret, http.MethodPost, "/api/biometrics/face/enroll/session", "7", "dev-7", "nonce-route-0000001", map[string]any{
		"consent_accepted": true,
	}))
	if rec1.Code != http.StatusOK {
		t.Fatalf("enroll/session expected 200, got %d: %s", rec1.Code, rec1.Body.String())
	}
	var enrSess map[string]any
	_ = json.Unmarshal(rec1.Body.Bytes(), &enrSess)
	sessionID := enrSess["session_id"].(string)

	// 2. POST /api/biometrics/face/enroll/complete
	rec2 := httptest.NewRecorder()
	router.ServeHTTP(rec2, signedReq(t, secret, http.MethodPost, "/api/biometrics/face/enroll/complete", "7", "dev-7", "nonce-route-0000002", map[string]any{
		"session_id": sessionID,
		"face_scan":  "ZmFjZXNjYW4=",
	}))
	if rec2.Code != http.StatusOK {
		t.Fatalf("enroll/complete expected 200, got %d: %s", rec2.Code, rec2.Body.String())
	}

	// 3. GET /api/biometrics/face/enroll/status
	rec3 := httptest.NewRecorder()
	router.ServeHTTP(rec3, signedReq(t, secret, http.MethodGet, "/api/biometrics/face/enroll/status", "7", "dev-7", "nonce-route-0000003", nil))
	if rec3.Code != http.StatusOK || !strings.Contains(rec3.Body.String(), `"enrolled":true`) {
		t.Fatalf("enroll/status expected enrolled=true, got %d: %s", rec3.Code, rec3.Body.String())
	}

	// 4. POST /api/biometrics/face/verify/session
	rec4 := httptest.NewRecorder()
	router.ServeHTTP(rec4, signedReq(t, secret, http.MethodPost, "/api/biometrics/face/verify/session", "7", "dev-7", "nonce-route-0000004", map[string]any{
		"purpose": "verify_login",
	}))
	if rec4.Code != http.StatusOK {
		t.Fatalf("verify/session expected 200, got %d: %s", rec4.Code, rec4.Body.String())
	}
	var verSess map[string]any
	_ = json.Unmarshal(rec4.Body.Bytes(), &verSess)

	// 5. POST /api/biometrics/face/verify/complete
	rec5 := httptest.NewRecorder()
	router.ServeHTTP(rec5, signedReq(t, secret, http.MethodPost, "/api/biometrics/face/verify/complete", "7", "dev-7", "nonce-route-0000005", map[string]any{
		"session_id": verSess["session_id"].(string),
		"purpose":    "verify_login",
		"face_scan":  "ZmFjZXNjYW4=",
	}))
	if rec5.Code != http.StatusOK || !strings.Contains(rec5.Body.String(), `"verified":true`) {
		t.Fatalf("verify/complete expected verified=true, got %d: %s", rec5.Code, rec5.Body.String())
	}

	// 6. POST /api/biometrics/face/session/cancel
	rec6a := httptest.NewRecorder()
	router.ServeHTTP(rec6a, signedReq(t, secret, http.MethodPost, "/api/biometrics/face/verify/session", "7", "dev-7", "nonce-route-0000006", map[string]any{}))
	var verSess2 map[string]any
	_ = json.Unmarshal(rec6a.Body.Bytes(), &verSess2)
	rec6b := httptest.NewRecorder()
	router.ServeHTTP(rec6b, signedReq(t, secret, http.MethodPost, "/api/biometrics/face/session/cancel", "7", "dev-7", "nonce-route-0000007", map[string]any{
		"session_id": verSess2["session_id"].(string),
	}))
	if rec6b.Code != http.StatusOK {
		t.Fatalf("session/cancel expected 200, got %d: %s", rec6b.Code, rec6b.Body.String())
	}

	// 7. DELETE /api/biometrics/face/enrollment
	rec7 := httptest.NewRecorder()
	router.ServeHTTP(rec7, signedReq(t, secret, http.MethodDelete, "/api/biometrics/face/enrollment", "7", "dev-7", "nonce-route-0000008", map[string]any{
		"reason": "user_withdraw",
	}))
	if rec7.Code != http.StatusOK || !strings.Contains(rec7.Body.String(), `"enrolled":false`) {
		t.Fatalf("DELETE enrollment expected 200 enrolled=false, got %d: %s", rec7.Code, rec7.Body.String())
	}
}
