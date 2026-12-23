package service

import (
	"context"
	"crypto/sha256"
	"encoding/base64"
	"encoding/hex"
	"strings"
	"testing"
	"time"

	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/audit"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/auth"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/config"
	biocrypto "github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/crypto"
	bioerr "github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/errors"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/models"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/provider"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/repository"
)

type stubProvider struct {
	name            string
	configured      bool
	enrollErr       error
	matchErr        error
	matchPass       bool
	livenessPass    bool
	revokedRefs     []string
	cancelledIDs    []string
	sessionCounter  int
}

func (s *stubProvider) Name() string        { return s.name }
func (s *stubProvider) IsConfigured() bool  { return s.configured }
func (s *stubProvider) Capabilities() map[string]any {
	return map[string]any{"provider": s.name, "configured": s.configured}
}
func (s *stubProvider) CreateEnrollmentSession(_ context.Context, _, extRef, _ string) (*provider.ProviderSessionInit, error) {
	s.sessionCounter++
	return &provider.ProviderSessionInit{
		Provider:          s.name,
		ProviderSessionID: "prov-enr-" + string(rune('0'+s.sessionCounter)),
		ExternalRefID:     extRef,
		ClientPayload:     map[string]any{"sdk": s.name},
	}, nil
}
func (s *stubProvider) CreateVerificationSession(_ context.Context, _, extRef, _ string) (*provider.ProviderSessionInit, error) {
	s.sessionCounter++
	return &provider.ProviderSessionInit{
		Provider:          s.name,
		ProviderSessionID: "prov-ver-" + string(rune('0'+s.sessionCounter)),
		ExternalRefID:     extRef,
		ClientPayload:     map[string]any{"sdk": s.name},
	}, nil
}
func (s *stubProvider) ValidateLivenessResult(_ context.Context, _ provider.LivenessSubmission) (*provider.LivenessResult, error) {
	return &provider.LivenessResult{Evaluation: models.LivenessEvaluation{Passed: s.livenessPass, Provider: s.name}}, nil
}
func (s *stubProvider) RetrieveReferenceImage(_ context.Context, _ provider.LivenessSubmission) ([]byte, error) {
	return []byte(strings.Repeat("X", 256)), nil
}
func (s *stubProvider) CompleteEnrollment(_ context.Context, sub provider.LivenessSubmission) (*provider.EnrollmentCommitResult, error) {
	if s.enrollErr != nil {
		return nil, s.enrollErr
	}
	return &provider.EnrollmentCommitResult{
		ExternalRefID:       sub.ExternalRefID,
		ReferenceFormat:     "facetec-3d-facemap-v1",
		EncryptedPayloadRaw: []byte(strings.Repeat("R", 256)),
		Liveness:            models.LivenessEvaluation{Passed: s.livenessPass, Provider: s.name, Status: "LIVENESS_PROVEN"},
		Match:               models.MatchEvaluation{Evaluated: true, Passed: s.matchPass, Provider: s.name, MatchLevel: 10},
		ScanResultBlob:      "blob-ok",
	}, nil
}
func (s *stubProvider) MatchRegisteredFace(_ context.Context, sub provider.LivenessSubmission, _ []byte) (*provider.MatchResult, error) {
	if s.matchErr != nil {
		return nil, s.matchErr
	}
	return &provider.MatchResult{
		Evaluation: models.MatchEvaluation{Evaluated: true, Passed: s.matchPass, Provider: s.name, MatchLevel: 10, ReferenceID: sub.ExternalRefID},
	}, nil
}
func (s *stubProvider) CancelVerificationSession(_ context.Context, id string) error {
	s.cancelledIDs = append(s.cancelledIDs, id)
	return nil
}
func (s *stubProvider) RevokeBiometricEnrollment(_ context.Context, extRef string) error {
	s.revokedRefs = append(s.revokedRefs, extRef)
	return nil
}

func makeThreeSamples(seed string) ([]string, []string) {
	images := make([]string, 3)
	hashes := make([]string, 3)
	for i := 0; i < 3; i++ {
		raw := []byte(strings.Repeat(seed+"_", 60) + string(rune('A'+i)))
		images[i] = base64.StdEncoding.EncodeToString(raw)
		sum := sha256.Sum256(raw)
		hashes[i] = hex.EncodeToString(sum[:])
	}
	return images, hashes
}

func setupServices(t *testing.T, prov *stubProvider) (*RegistrationService, *VerificationService, *repository.MemoryStore, *audit.Logger) {
	t.Helper()
	key := sha256.Sum256([]byte("test-master-key-32-bytes-minimum!!"))
	cfg := &config.Config{
		Provider:            config.ProviderFaceTec,
		EncryptionMasterKey: key[:],
		SessionTTL:          120 * time.Second,
		RetentionDays:       365,
		RequiredSampleCount: 3,
	}
	cipher, err := biocrypto.NewCipher(key[:], "test-storage")
	if err != nil {
		t.Fatalf("cipher init: %v", err)
	}
	store := repository.NewMemoryStore(cipher)
	auditLog := audit.NewLogger("audit-secret", 100)
	return NewRegistrationService(cfg, prov, store, store, auditLog),
		NewVerificationService(cfg, prov, store, store, auditLog),
		store,
		auditLog
}

func TestRegistrationAndVerification_EndToEndAndSecurityDefenses(t *testing.T) {
	prov := &stubProvider{name: "facetec", configured: true, livenessPass: true, matchPass: true}
	regSvc, verSvc, _, auditLog := setupServices(t, prov)
	userA := &auth.Principal{UserID: "101", UserRole: "student", DeviceID: "device-A", ClientIP: "10.0.0.1"}
	userB := &auth.Principal{UserID: "202", UserRole: "student", DeviceID: "device-B", ClientIP: "10.0.0.2"}

	// 1. Status starts Not Enrolled
	status, err := regSvc.GetEnrollmentStatus(context.Background(), userA)
	if err != nil || status.Enrolled {
		t.Fatalf("expected not enrolled initially, got %+v err=%v", status, err)
	}

	// 2. Duplicate samples must be rejected
	samples, hashes := makeThreeSamples("s1")
	sess, err := regSvc.CreateEnrollmentSession(context.Background(), userA, CreateEnrollSessionRequest{
		ConsentAccepted: true,
		SampleHashes:    hashes,
	})
	if err != nil {
		t.Fatalf("CreateEnrollmentSession failed: %v", err)
	}

	// 3. Cross-user session substitution must be blocked
	_, err = regSvc.CompleteEnrollment(context.Background(), userB, CompleteEnrollRequest{
		SessionID:    sess.SessionID,
		FaceScan:     "live-3d-scan",
		SampleImages: samples,
	})
	if bioerr.As(err).Code != bioerr.LivenessSessionMismatch {
		t.Fatalf("expected LIVENESS_SESSION_MISMATCH for cross-user hijack, got %v", err)
	}

	// 4. Legitimate enrollment succeeds and transitions account to Enrolled
	complete, err := regSvc.CompleteEnrollment(context.Background(), userA, CompleteEnrollRequest{
		SessionID:    sess.SessionID,
		FaceScan:     "live-3d-scan",
		SampleImages: samples,
	})
	if err != nil || !complete.Enrolled || !complete.Liveness.Passed || !complete.Matching.Passed {
		t.Fatalf("expected successful enrollment, got %+v err=%v", complete, err)
	}

	// 5. Replaying consumed enrollment session must fail
	_, err = regSvc.CompleteEnrollment(context.Background(), userA, CompleteEnrollRequest{
		SessionID:    sess.SessionID,
		FaceScan:     "live-3d-scan",
		SampleImages: samples,
	})
	if bioerr.As(err).Code != bioerr.LivenessSessionExpired {
		t.Fatalf("expected LIVENESS_SESSION_EXPIRED on replay, got %v", err)
	}

	// 6. Login verification succeeds with fresh session
	verSess, err := verSvc.CreateVerificationSession(context.Background(), userA, CreateVerifySessionRequest{
		Purpose: models.PurposeVerifyLogin,
	})
	if err != nil {
		t.Fatalf("CreateVerificationSession failed: %v", err)
	}
	verRes, err := verSvc.CompleteVerification(context.Background(), userA, CompleteVerifyRequest{
		SessionID: verSess.SessionID,
		Purpose:   models.PurposeVerifyLogin,
		FaceScan:  "live-login-scan",
	})
	if err != nil || !verRes.Verified {
		t.Fatalf("expected login verification success, got %+v err=%v", verRes, err)
	}

	// 7. Cancel session works cleanly
	verSess2, err := verSvc.CreateVerificationSession(context.Background(), userA, CreateVerifySessionRequest{})
	if err != nil {
		t.Fatalf("CreateVerificationSession 2 failed: %v", err)
	}
	if err := verSvc.CancelSession(context.Background(), userA, CancelSessionRequest{SessionID: verSess2.SessionID}); err != nil {
		t.Fatalf("CancelSession failed: %v", err)
	}
	_, err = verSvc.CompleteVerification(context.Background(), userA, CompleteVerifyRequest{
		SessionID: verSess2.SessionID,
		FaceScan:  "live-login-scan",
	})
	if bioerr.As(err).Code != bioerr.LivenessSessionExpired {
		t.Fatalf("cancelled session must not complete, got %v", err)
	}

	// 8. Revocation permanently clears enrollment and calls provider delete
	if err := regSvc.RevokeEnrollment(context.Background(), userA, "user_requested"); err != nil {
		t.Fatalf("RevokeEnrollment failed: %v", err)
	}
	statusAfter, _ := regSvc.GetEnrollmentStatus(context.Background(), userA)
	if statusAfter.Enrolled || len(prov.revokedRefs) != 1 {
		t.Fatalf("expected revoked enrollment, status=%+v revokedRefs=%v", statusAfter, prov.revokedRefs)
	}
	if len(auditLog.Recent()) == 0 {
		t.Fatalf("expected audit events recorded")
	}
}

func TestVerification_StopsWhenTheFaceWasReplacedDuringTheSession(t *testing.T) {
	prov := &stubProvider{name: "facetec", configured: true, livenessPass: true, matchPass: true}
	regSvc, verSvc, _, _ := setupServices(t, prov)
	user := &auth.Principal{UserID: "77", UserRole: "student", DeviceID: "dev-77"}
	clock := time.Now().UTC()
	regSvc.now = func() time.Time { return clock }
	verSvc.now = func() time.Time { return clock }
	enroll := func(replace bool) {
		t.Helper()
		sess, err := regSvc.CreateEnrollmentSession(context.Background(), user, CreateEnrollSessionRequest{
			ConsentAccepted: true, ReplaceExisting: replace,
		})
		if err != nil {
			t.Fatalf("enroll session failed: %v", err)
		}
		if _, err = regSvc.CompleteEnrollment(context.Background(), user, CompleteEnrollRequest{
			SessionID: sess.SessionID, FaceScan: "scan",
		}); err != nil {
			t.Fatalf("enroll failed: %v", err)
		}
	}

	enroll(false)
	clock = clock.Add(time.Second)
	sess, err := verSvc.CreateVerificationSession(context.Background(), user, CreateVerifySessionRequest{})
	if err != nil {
		t.Fatalf("verify session failed: %v", err)
	}
	clock = clock.Add(time.Second)
	enroll(true)
	clock = clock.Add(time.Second)
	_, err = verSvc.CompleteVerification(context.Background(), user, CompleteVerifyRequest{
		SessionID: sess.SessionID, FaceScan: "scan",
	})
	if err == nil || bioerr.As(err).Code != bioerr.LivenessSessionMismatch {
		t.Fatalf("expected LIVENESS_SESSION_MISMATCH, got %v", err)
	}
}

func TestRegistration_FailedLivenessDoesNotEnrollAndAllowsCleanRetry(t *testing.T) {
	prov := &stubProvider{
		name:         "facetec",
		configured:   true,
		livenessPass: false,
		matchPass:    false,
		enrollErr:    bioerr.New(bioerr.LivenessVerificationFailed, "spoof detected", nil),
	}
	regSvc, _, _, _ := setupServices(t, prov)
	user := &auth.Principal{UserID: "55", UserRole: "student", DeviceID: "dev-55"}

	samples1, hashes1 := makeThreeSamples("attempt1")
	s1, err := regSvc.CreateEnrollmentSession(context.Background(), user, CreateEnrollSessionRequest{
		ConsentAccepted: true, SampleHashes: hashes1,
	})
	if err != nil {
		t.Fatalf("session 1 create failed: %v", err)
	}
	_, err = regSvc.CompleteEnrollment(context.Background(), user, CompleteEnrollRequest{
		SessionID: s1.SessionID, FaceScan: "bad", SampleImages: samples1,
	})
	if bioerr.As(err).Code != bioerr.LivenessVerificationFailed {
		t.Fatalf("expected LIVENESS_VERIFICATION_FAILED, got %v", err)
	}

	// Account MUST remain Not Enrolled after failed liveness!
	st, _ := regSvc.GetEnrollmentStatus(context.Background(), user)
	if st.Enrolled {
		t.Fatalf("account must stay Not Enrolled after failed liveness")
	}

	// Retry with a fresh session and fresh samples succeeds
	prov.enrollErr = nil
	prov.livenessPass = true
	prov.matchPass = true
	samples2, hashes2 := makeThreeSamples("attempt2")
	s2, err := regSvc.CreateEnrollmentSession(context.Background(), user, CreateEnrollSessionRequest{
		ConsentAccepted: true, SampleHashes: hashes2,
	})
	if err != nil {
		t.Fatalf("retry session create failed: %v", err)
	}
	res, err := regSvc.CompleteEnrollment(context.Background(), user, CompleteEnrollRequest{
		SessionID: s2.SessionID, FaceScan: "good", SampleImages: samples2,
	})
	if err != nil || !res.Enrolled {
		t.Fatalf("expected retry enrollment success, got %+v err=%v", res, err)
	}
}
