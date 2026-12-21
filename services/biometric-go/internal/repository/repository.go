package repository

import (
	"context"
	"time"

	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/models"
)

// SessionStore persists short-lived, single-use biometric sessions with atomic state transitions.
type SessionStore interface {
	CreateSession(ctx context.Context, session *models.BiometricSession) error
	GetSession(ctx context.Context, sessionID string) (*models.BiometricSession, error)
	// ClaimSession atomically verifies ownership, device binding, purpose, and non-expiry,
	// transitioning the session from Created -> InProgress so it cannot be replayed concurrently.
	ClaimSession(ctx context.Context, sessionID, userID, deviceID string, purpose models.SessionPurpose, now time.Time) (*models.BiometricSession, error)
	FinishSession(ctx context.Context, sessionID string, status models.SessionStatus, errorCode string, completedAt time.Time) error
	CancelSession(ctx context.Context, sessionID, userID, deviceID string, now time.Time) (*models.BiometricSession, error)
}

// EnrollmentRepository stores encrypted biometric enrollment records isolated from account data.
type EnrollmentRepository interface {
	GetActiveEnrollment(ctx context.Context, userID string) (*models.EnrollmentRecord, []byte, error)
	SaveEnrollment(ctx context.Context, record *models.EnrollmentRecord, rawReference []byte) error
	RevokeEnrollment(ctx context.Context, userID, reason string, revokedAt time.Time) (*models.EnrollmentRecord, error)
	// ClaimSampleHashes rejects reuse of identical raw sample frames across attempts (replay defense).
	ClaimSampleHashes(ctx context.Context, userID string, hashes []string, ttl time.Duration, now time.Time) bool
}
