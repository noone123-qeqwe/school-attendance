package provider

import (
	"context"

	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/models"
)

// ProviderSessionInit carries safe client-side initialization parameters returned by a provider.
// Server secrets, private keys, and IAM credentials MUST NEVER appear here.
type ProviderSessionInit struct {
	Provider          string         `json:"provider"`
	ProviderSessionID string         `json:"provider_session_id"`
	ExternalRefID     string         `json:"external_ref_id"`
	ClientPayload     map[string]any `json:"client_payload"`
}

// LivenessSubmission carries the live SDK output submitted by the client after completing
// the provider's genuine live capture experience (never a static webcam screenshot).
type LivenessSubmission struct {
	SessionID               string   `json:"session_id"`
	ProviderSessionID       string   `json:"provider_session_id,omitempty"`
	ExternalRefID           string   `json:"external_ref_id,omitempty"`
	FaceScanBase64          string   `json:"face_scan,omitempty"`                      // FaceTec 3D FaceScan blob
	AuditTrailImageBase64   string   `json:"audit_trail_image,omitempty"`              // FaceTec audit trail image
	LowQualityAuditBase64   string   `json:"low_quality_audit_trail_image,omitempty"`  // FaceTec low-quality audit trail
	ClientUserAgent         string   `json:"client_user_agent,omitempty"`              // FaceTec Device SDK X-User-Agent
	SampleImagesBase64      []string `json:"sample_images,omitempty"`                  // Optional 3 reviewed reference samples for cross-consistency matching
	StoredReferenceBytes    []byte   `json:"-"`                                        // Decrypted enrolled biometric reference (server-only)
}

// LivenessResult captures genuine provider-side liveness verification output.
type LivenessResult struct {
	Evaluation          models.LivenessEvaluation
	ReferenceImageBytes []byte // Reference image returned by provider (e.g. AWS ReferenceImage / FaceTec audit image)
	ReferenceFormat     string
	ProviderRefID       string
	ScanResultBlob      string // FaceTec Device SDK scanResultBlob for client UI completion
}

// MatchResult captures independent provider-side biometric face matching output.
type MatchResult struct {
	Evaluation     models.MatchEvaluation
	ScanResultBlob string
}

// EnrollmentCommitResult captures the persisted provider-side enrollment artifact.
type EnrollmentCommitResult struct {
	ExternalRefID       string
	ReferenceFormat     string
	EncryptedPayloadRaw []byte // Raw bytes to be encrypted at rest by Go repository
	Liveness            models.LivenessEvaluation
	Match               models.MatchEvaluation
	ScanResultBlob      string
}

// LivenessProvider decouples registration and verification orchestration from any single biometric vendor.
type LivenessProvider interface {
	Name() string
	IsConfigured() bool
	Capabilities() map[string]any

	CreateEnrollmentSession(ctx context.Context, userID, externalRefID, deviceID string) (*ProviderSessionInit, error)
	CreateVerificationSession(ctx context.Context, userID, externalRefID, deviceID string) (*ProviderSessionInit, error)
	ValidateLivenessResult(ctx context.Context, submission LivenessSubmission) (*LivenessResult, error)
	RetrieveReferenceImage(ctx context.Context, submission LivenessSubmission) ([]byte, error)
	MatchRegisteredFace(ctx context.Context, submission LivenessSubmission, referenceBytes []byte) (*MatchResult, error)
	CompleteEnrollment(ctx context.Context, submission LivenessSubmission) (*EnrollmentCommitResult, error)
	CancelVerificationSession(ctx context.Context, providerSessionID string) error
	RevokeBiometricEnrollment(ctx context.Context, externalRefID string) error
}
