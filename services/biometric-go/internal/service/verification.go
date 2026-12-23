package service

import (
	"context"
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

// CreateVerifySessionRequest starts a live verification ceremony (sign-in, attendance, or device auth).
type CreateVerifySessionRequest struct {
	Purpose models.SessionPurpose `json:"purpose,omitempty"`
}

// CreateVerifySessionResponse returns safe client initialization data for live verification.
type CreateVerifySessionResponse struct {
	Success           bool                  `json:"success"`
	SessionID         string                `json:"session_id"`
	Provider          string                `json:"provider"`
	ProviderSessionID string                `json:"provider_session_id"`
	Purpose           models.SessionPurpose `json:"purpose"`
	ExpiresInSeconds  int                   `json:"expires_in_seconds"`
	ExpiresAt         time.Time             `json:"expires_at"`
	ClientPayload     map[string]any        `json:"client_payload"`
}

// CompleteVerifyRequest submits live provider SDK capture data for backend verification.
type CompleteVerifyRequest struct {
	SessionID            string                `json:"session_id"`
	ProviderSessionID    string                `json:"provider_session_id,omitempty"`
	Purpose              models.SessionPurpose `json:"purpose,omitempty"`
	FaceScan             string                `json:"face_scan,omitempty"`
	AuditTrailImage      string                `json:"audit_trail_image,omitempty"`
	LowQualityAuditImage string                `json:"low_quality_audit_trail_image,omitempty"`
	ClientUserAgent      string                `json:"client_user_agent,omitempty"`
}

// CompleteVerifyResponse reports independent liveness & face matching decisions from the backend.
type CompleteVerifyResponse struct {
	Success        bool                      `json:"success"`
	Verified       bool                      `json:"verified"`
	Provider       string                    `json:"provider"`
	Purpose        models.SessionPurpose     `json:"purpose"`
	Liveness       models.LivenessEvaluation `json:"liveness"`
	Matching       models.MatchEvaluation    `json:"matching"`
	VerifiedAt     time.Time                 `json:"verified_at"`
	ScanResultBlob string                    `json:"scan_result_blob,omitempty"`
	Message        string                    `json:"message"`
}

// CancelSessionRequest cancels an active enrollment or verification session.
type CancelSessionRequest struct {
	SessionID string `json:"session_id"`
}

// VerificationService orchestrates subsequent face sign-in, attendance, and device-auth verification.
type VerificationService struct {
	cfg      *config.Config
	provider provider.LivenessProvider
	sessions repository.SessionStore
	repo     repository.EnrollmentRepository
	audit    *audit.Logger
	now      func() time.Time
}

// NewVerificationService constructs the face verification service.
func NewVerificationService(
	cfg *config.Config,
	prov provider.LivenessProvider,
	sessions repository.SessionStore,
	repo repository.EnrollmentRepository,
	auditLog *audit.Logger,
) *VerificationService {
	return &VerificationService{
		cfg:      cfg,
		provider: prov,
		sessions: sessions,
		repo:     repo,
		audit:    auditLog,
		now:      func() time.Time { return time.Now().UTC() },
	}
}

// CreateVerificationSession checks active enrollment compatibility and creates a fresh single-use session.
func (s *VerificationService) CreateVerificationSession(ctx context.Context, principal *auth.Principal, req CreateVerifySessionRequest) (*CreateVerifySessionResponse, error) {
	purpose := normalizeVerifyPurpose(req.Purpose)

	rec, _, err := s.repo.GetActiveEnrollment(ctx, principal.UserID)
	if err != nil {
		bio := bioerr.As(err)
		s.log(principal, "", purpose, "verify_session_create", "failure", nil, nil, string(bio.Code))
		return nil, bio
	}
	if rec == nil || rec.Status != models.EnrollmentEnrolled {
		err := bioerr.WithMessage(
			bioerr.FaceMatchFailed,
			"No active face enrollment was found for this account. Register your face in Settings first.",
			"no active enrollment for user",
			nil,
		)
		err.HTTPStatus = 404
		s.log(principal, "", purpose, "verify_session_create", "failure", nil, nil, string(err.Code))
		return nil, err
	}
	if rec.Provider != s.provider.Name() {
		err := bioerr.WithMessage(
			bioerr.LivenessSessionCreationFailed,
			"Your saved face enrollment uses an older format. Please re-register your face in Settings.",
			"enrolled provider "+rec.Provider+" incompatible with active provider "+s.provider.Name(),
			nil,
		)
		err.HTTPStatus = 409
		s.log(principal, "", purpose, "verify_session_create", "failure", nil, nil, string(err.Code))
		return nil, err
	}

	provInit, err := s.provider.CreateVerificationSession(ctx, principal.UserID, rec.ExternalRefID, principal.DeviceID)
	if err != nil {
		bio := bioerr.As(err)
		s.log(principal, "", purpose, "verify_session_create", "failure", nil, nil, string(bio.Code))
		return nil, bio
	}

	now := s.now()
	sessionID := randomID("ver_")
	session := &models.BiometricSession{
		ID:                sessionID,
		UserID:            principal.UserID,
		DeviceID:          principal.DeviceID,
		Purpose:           purpose,
		Provider:          s.provider.Name(),
		ProviderSessionID: provInit.ProviderSessionID,
		ExternalRefID:     rec.ExternalRefID,
		Status:            models.SessionCreated,
		ClientPayload:     provInit.ClientPayload,
		CreatedAt:         now,
		ExpiresAt:         now.Add(s.cfg.SessionTTL),
	}
	if err := s.sessions.CreateSession(ctx, session); err != nil {
		bio := bioerr.As(err)
		s.log(principal, sessionID, purpose, "verify_session_create", "failure", nil, nil, string(bio.Code))
		return nil, bio
	}

	s.log(principal, sessionID, purpose, "verify_session_create", "success", nil, nil, "")
	return &CreateVerifySessionResponse{
		Success:           true,
		SessionID:         sessionID,
		Provider:          s.provider.Name(),
		ProviderSessionID: provInit.ProviderSessionID,
		Purpose:           purpose,
		ExpiresInSeconds:  int(s.cfg.SessionTTL.Seconds()),
		ExpiresAt:         session.ExpiresAt,
		ClientPayload:     provInit.ClientPayload,
	}, nil
}

// CompleteVerification atomically consumes the verification session, independently evaluates genuine
// live liveness and backend biometric matching against the registered face reference, and returns
// verified=true ONLY when every check passes.
func (s *VerificationService) CompleteVerification(ctx context.Context, principal *auth.Principal, req CompleteVerifyRequest) (*CompleteVerifyResponse, error) {
	purpose := normalizeVerifyPurpose(req.Purpose)
	now := s.now()

	session, err := s.sessions.ClaimSession(ctx, strings.TrimSpace(req.SessionID), principal.UserID, principal.DeviceID, purpose, now)
	if err != nil {
		bio := bioerr.As(err)
		s.log(principal, req.SessionID, purpose, "verify_complete", "failure", nil, nil, string(bio.Code))
		return nil, bio
	}

	failSession := func(err error, livenessPass, matchPass *bool) (*CompleteVerifyResponse, error) {
		bio := bioerr.As(err)
		_ = s.sessions.FinishSession(ctx, session.ID, models.SessionFailed, string(bio.Code), s.now())
		s.log(principal, session.ID, purpose, "verify_complete", "failure", livenessPass, matchPass, string(bio.Code))
		return nil, bio
	}

	if req.ProviderSessionID != "" && req.ProviderSessionID != session.ProviderSessionID {
		return failSession(bioerr.New(bioerr.LivenessSessionMismatch, "provider session id mismatch", nil), nil, nil)
	}

	rec, rawRef, err := s.repo.GetActiveEnrollment(ctx, principal.UserID)
	if err != nil {
		return failSession(err, nil, nil)
	}
	if rec == nil || rec.Status != models.EnrollmentEnrolled || rec.ExternalRefID != session.ExternalRefID ||
		// The reference id is fixed per user, so a replaced face is only visible in its date.
		rec.EnrolledAt.After(session.CreatedAt) {
		return failSession(bioerr.New(bioerr.LivenessSessionMismatch, "enrollment changed or revoked during verification", nil), nil, nil)
	}

	sub := provider.LivenessSubmission{
		SessionID:             session.ID,
		ProviderSessionID:     session.ProviderSessionID,
		ExternalRefID:         rec.ExternalRefID,
		FaceScanBase64:        req.FaceScan,
		AuditTrailImageBase64: req.AuditTrailImage,
		LowQualityAuditBase64: req.LowQualityAuditImage,
		ClientUserAgent:       req.ClientUserAgent,
		StoredReferenceBytes:  rawRef,
	}

	matchRes, err := s.provider.MatchRegisteredFace(ctx, sub, rawRef)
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

	if matchRes == nil || !matchRes.Evaluation.Evaluated || !matchRes.Evaluation.Passed {
		livenessTrue := true
		matchFalse := false
		return failSession(bioerr.New(bioerr.FaceMatchFailed, "face match did not pass backend criteria", nil), &livenessTrue, &matchFalse)
	}

	verifiedAt := s.now()
	_ = s.sessions.FinishSession(ctx, session.ID, models.SessionCompleted, "", verifiedAt)
	livenessTrue := true
	matchTrue := true
	s.log(principal, session.ID, purpose, "verify_complete", "success", &livenessTrue, &matchTrue, "")

	return &CompleteVerifyResponse{
		Success:  true,
		Verified: true,
		Provider: s.provider.Name(),
		Purpose:  purpose,
		Liveness: models.LivenessEvaluation{
			Passed:      true,
			Provider:    s.provider.Name(),
			Status:      "LIVENESS_VERIFIED",
			ReferenceID: session.ProviderSessionID,
		},
		Matching:       matchRes.Evaluation,
		VerifiedAt:     verifiedAt,
		ScanResultBlob: matchRes.ScanResultBlob,
		Message:        "Live face liveness and identity verified.",
	}, nil
}

// CancelSession cancels an active enrollment or verification session cleanly.
func (s *VerificationService) CancelSession(ctx context.Context, principal *auth.Principal, req CancelSessionRequest) error {
	session, err := s.sessions.CancelSession(ctx, strings.TrimSpace(req.SessionID), principal.UserID, principal.DeviceID, s.now())
	if err != nil {
		bio := bioerr.As(err)
		s.log(principal, req.SessionID, "", "session_cancel", "failure", nil, nil, string(bio.Code))
		return bio
	}
	if session.ProviderSessionID != "" {
		_ = s.provider.CancelVerificationSession(ctx, session.ProviderSessionID)
	}
	s.log(principal, session.ID, session.Purpose, "session_cancel", "cancelled", nil, nil, "")
	return nil
}

func normalizeVerifyPurpose(p models.SessionPurpose) models.SessionPurpose {
	switch p {
	case models.PurposeVerifyLogin, models.PurposeVerifyAttendance, models.PurposeVerifyDeviceAuth:
		return p
	default:
		return models.PurposeVerifyLogin
	}
}

func (s *VerificationService) log(p *auth.Principal, sessionID string, purpose models.SessionPurpose, eventType, outcome string, liveness, match *bool, errCode string) {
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
		Purpose:      string(purpose),
		LivenessPass: liveness,
		MatchPass:    match,
		ErrorCode:    errCode,
	}, p.DeviceID, p.ClientIP)
}
