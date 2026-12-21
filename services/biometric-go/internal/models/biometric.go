package models

import "time"

// SessionPurpose distinguishes enrollment from subsequent authentication ceremonies.
type SessionPurpose string

const (
	PurposeEnroll           SessionPurpose = "enroll"
	PurposeVerifyLogin      SessionPurpose = "verify_login"
	PurposeVerifyAttendance SessionPurpose = "verify_attendance"
	PurposeVerifyDeviceAuth SessionPurpose = "verify_device_auth"
)

// SessionStatus enforces single-use atomic state transitions.
type SessionStatus string

const (
	SessionCreated    SessionStatus = "created"
	SessionInProgress SessionStatus = "in_progress"
	SessionCompleted  SessionStatus = "completed"
	SessionFailed     SessionStatus = "failed"
	SessionCancelled  SessionStatus = "cancelled"
	SessionExpired    SessionStatus = "expired"
)

// EnrollmentStatus represents authoritative backend biometric enrollment state.
type EnrollmentStatus string

const (
	EnrollmentNotEnrolled EnrollmentStatus = "not_enrolled"
	EnrollmentEnrolled    EnrollmentStatus = "enrolled"
	EnrollmentRevoked     EnrollmentStatus = "revoked"
)

// BiometricSession represents a short-lived, single-use, user- and device-bound liveness ceremony.
type BiometricSession struct {
	ID                string         `json:"session_id"`
	UserID            string         `json:"user_id"`
	DeviceID          string         `json:"device_id"`
	Purpose           SessionPurpose `json:"purpose"`
	Provider          string         `json:"provider"`
	ProviderSessionID string         `json:"provider_session_id"`
	ExternalRefID     string         `json:"external_ref_id"`
	Status            SessionStatus  `json:"status"`
	ConsentAccepted   bool           `json:"consent_accepted"`
	ConsentVersion    string         `json:"consent_version,omitempty"`
	ReplaceExisting   bool           `json:"replace_existing"`
	SampleHashes      []string       `json:"sample_hashes,omitempty"`
	ClientPayload     map[string]any `json:"client_payload,omitempty"`
	CreatedAt         time.Time      `json:"created_at"`
	ExpiresAt         time.Time      `json:"expires_at"`
	CompletedAt       *time.Time     `json:"completed_at,omitempty"`
	ErrorCode         string         `json:"error_code,omitempty"`
}

// EnrollmentRecord stores encrypted biometric reference metadata isolated from account profile fields.
type EnrollmentRecord struct {
	UserID             string           `json:"user_id"`
	Status             EnrollmentStatus `json:"status"`
	Provider           string           `json:"provider"`
	ExternalRefID      string           `json:"external_ref_id"`
	ReferenceFormat    string           `json:"reference_format"`
	EncryptedReference string           `json:"-"` // AES-256-GCM ciphertext; never exposed in JSON
	ReferenceSHA256    string           `json:"reference_sha256,omitempty"`
	SampleCount        int              `json:"sample_count"`
	ConsentVersion     string           `json:"consent_version"`
	ConsentedAt        time.Time        `json:"consented_at"`
	LivenessVerifiedAt time.Time        `json:"liveness_verified_at"`
	RetentionExpiresAt time.Time        `json:"retention_expires_at"`
	EnrolledAt         time.Time        `json:"enrolled_at"`
	UpdatedAt          time.Time        `json:"updated_at"`
	RevokedAt          *time.Time       `json:"revoked_at,omitempty"`
	RevokedReason      string           `json:"revoked_reason,omitempty"`
}

// LivenessEvaluation records genuine liveness results independently of face matching.
type LivenessEvaluation struct {
	Passed      bool    `json:"passed"`
	Provider    string  `json:"provider"`
	Status      string  `json:"status"`
	Confidence  float64 `json:"confidence,omitempty"`
	Threshold   float64 `json:"threshold,omitempty"`
	ReferenceID string  `json:"reference_id,omitempty"`
}

// MatchEvaluation records face matching results independently of liveness.
type MatchEvaluation struct {
	Evaluated   bool    `json:"evaluated"`
	Passed      bool    `json:"passed"`
	Provider    string  `json:"provider"`
	Similarity  float64 `json:"similarity,omitempty"`
	MatchLevel  int     `json:"match_level,omitempty"`
	Threshold   float64 `json:"threshold,omitempty"`
	ReferenceID string  `json:"reference_id,omitempty"`
}

// QualityEvaluation records multi-sample validation independently of liveness.
type QualityEvaluation struct {
	SampleCount     int  `json:"sample_count"`
	RequiredSamples int  `json:"required_samples"`
	DistinctSamples bool `json:"distinct_samples"`
	Passed          bool `json:"passed"`
}

// EnrollmentStatusResponse is returned by GET /api/biometrics/face/enroll/status.
type EnrollmentStatusResponse struct {
	Enrolled           bool             `json:"enrolled"`
	Status             EnrollmentStatus `json:"status"`
	Provider           string           `json:"provider"`
	ProviderConfigured bool             `json:"provider_configured"`
	ReferenceFormat    string           `json:"reference_format,omitempty"`
	SampleCount        int              `json:"sample_count,omitempty"`
	ConsentVersion     string           `json:"consent_version,omitempty"`
	EnrolledAt         *time.Time       `json:"enrolled_at,omitempty"`
	LivenessVerifiedAt *time.Time       `json:"liveness_verified_at,omitempty"`
	RetentionExpiresAt *time.Time       `json:"retention_expires_at,omitempty"`
	Capabilities       map[string]any   `json:"capabilities,omitempty"`
}
