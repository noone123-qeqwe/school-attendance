package repository

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"sync"
	"time"

	biocrypto "github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/crypto"
	bioerr "github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/errors"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/models"
)

// MemoryStore is a concurrency-safe, AES-256-GCM encrypted repository and single-use session store.
type MemoryStore struct {
	mu          sync.Mutex
	cipher      *biocrypto.Cipher
	sessions    map[string]*models.BiometricSession
	enrollments map[string]*models.EnrollmentRecord
	frameHashes map[string]time.Time
}

// NewMemoryStore initializes a concurrency-safe encrypted biometric store.
func NewMemoryStore(cipher *biocrypto.Cipher) *MemoryStore {
	return &MemoryStore{
		cipher:      cipher,
		sessions:    make(map[string]*models.BiometricSession),
		enrollments: make(map[string]*models.EnrollmentRecord),
		frameHashes: make(map[string]time.Time),
	}
}

func (m *MemoryStore) CreateSession(_ context.Context, session *models.BiometricSession) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	copied := *session
	copied.SampleHashes = append([]string(nil), session.SampleHashes...)
	m.sessions[session.ID] = &copied
	return nil
}

func (m *MemoryStore) GetSession(_ context.Context, sessionID string) (*models.BiometricSession, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	s, ok := m.sessions[sessionID]
	if !ok {
		return nil, bioerr.New(bioerr.LivenessSessionMismatch, "session not found", nil)
	}
	copied := *s
	copied.SampleHashes = append([]string(nil), s.SampleHashes...)
	return &copied, nil
}

func (m *MemoryStore) ClaimSession(_ context.Context, sessionID, userID, deviceID string, purpose models.SessionPurpose, now time.Time) (*models.BiometricSession, error) {
	m.mu.Lock()
	defer m.mu.Unlock()

	s, ok := m.sessions[sessionID]
	if !ok {
		return nil, bioerr.New(bioerr.LivenessSessionMismatch, "unknown biometric session", nil)
	}
	if s.UserID != userID {
		return nil, bioerr.New(bioerr.LivenessSessionMismatch, "session user mismatch", nil)
	}
	if s.DeviceID != "" && deviceID != "" && s.DeviceID != deviceID {
		return nil, bioerr.New(bioerr.LivenessSessionMismatch, "session device mismatch", nil)
	}
	if s.Purpose != purpose {
		return nil, bioerr.New(bioerr.LivenessSessionMismatch, "session purpose mismatch", nil)
	}
	if s.Status == models.SessionExpired || now.After(s.ExpiresAt) {
		s.Status = models.SessionExpired
		return nil, bioerr.New(bioerr.LivenessSessionExpired, "biometric session expired", nil)
	}
	if s.Status != models.SessionCreated {
		return nil, bioerr.New(bioerr.LivenessSessionExpired, "biometric session already consumed or cancelled", nil)
	}

	s.Status = models.SessionInProgress
	copied := *s
	copied.SampleHashes = append([]string(nil), s.SampleHashes...)
	return &copied, nil
}

func (m *MemoryStore) FinishSession(_ context.Context, sessionID string, status models.SessionStatus, errorCode string, completedAt time.Time) error {
	m.mu.Lock()
	defer m.mu.Unlock()
	s, ok := m.sessions[sessionID]
	if !ok {
		return nil
	}
	s.Status = status
	s.ErrorCode = errorCode
	t := completedAt.UTC()
	s.CompletedAt = &t
	return nil
}

func (m *MemoryStore) CancelSession(_ context.Context, sessionID, userID, deviceID string, now time.Time) (*models.BiometricSession, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	s, ok := m.sessions[sessionID]
	if !ok {
		return nil, bioerr.New(bioerr.LivenessSessionMismatch, "session not found for cancel", nil)
	}
	if s.UserID != userID {
		return nil, bioerr.New(bioerr.LivenessSessionMismatch, "cannot cancel another user's session", nil)
	}
	if s.DeviceID != "" && deviceID != "" && s.DeviceID != deviceID {
		return nil, bioerr.New(bioerr.LivenessSessionMismatch, "cannot cancel another device's session", nil)
	}
	if s.Status == models.SessionCreated || s.Status == models.SessionInProgress {
		s.Status = models.SessionCancelled
		t := now.UTC()
		s.CompletedAt = &t
	}
	copied := *s
	return &copied, nil
}

func (m *MemoryStore) GetActiveEnrollment(_ context.Context, userID string) (*models.EnrollmentRecord, []byte, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	rec, ok := m.enrollments[userID]
	if !ok || rec.Status != models.EnrollmentEnrolled {
		return nil, nil, nil
	}
	var plaintext []byte
	if rec.EncryptedReference != "" {
		var err error
		plaintext, err = m.cipher.Decrypt(rec.EncryptedReference, "user:"+userID)
		if err != nil {
			return nil, nil, bioerr.New(bioerr.BiometricStorageFailed, "failed to decrypt biometric reference", err)
		}
	}
	copied := *rec
	return &copied, plaintext, nil
}

func (m *MemoryStore) SaveEnrollment(_ context.Context, record *models.EnrollmentRecord, rawReference []byte) error {
	m.mu.Lock()
	defer m.mu.Unlock()

	encrypted, err := m.cipher.Encrypt(rawReference, "user:"+record.UserID)
	if err != nil {
		return bioerr.New(bioerr.BiometricStorageFailed, "failed to encrypt biometric reference", err)
	}
	sum := sha256.Sum256(rawReference)
	copied := *record
	copied.EncryptedReference = encrypted
	copied.ReferenceSHA256 = hex.EncodeToString(sum[:])
	copied.Status = models.EnrollmentEnrolled
	copied.RevokedAt = nil
	copied.RevokedReason = ""
	m.enrollments[record.UserID] = &copied
	return nil
}

func (m *MemoryStore) RevokeEnrollment(_ context.Context, userID, reason string, revokedAt time.Time) (*models.EnrollmentRecord, error) {
	m.mu.Lock()
	defer m.mu.Unlock()
	rec, ok := m.enrollments[userID]
	if !ok {
		return nil, nil
	}
	copied := *rec
	t := revokedAt.UTC()
	rec.Status = models.EnrollmentRevoked
	rec.EncryptedReference = ""
	rec.ReferenceSHA256 = ""
	rec.RevokedAt = &t
	rec.RevokedReason = reason
	rec.UpdatedAt = t
	return &copied, nil
}

func (m *MemoryStore) ClaimSampleHashes(_ context.Context, userID string, hashes []string, ttl time.Duration, now time.Time) bool {
	if len(hashes) == 0 {
		return false
	}
	m.mu.Lock()
	defer m.mu.Unlock()

	for k, exp := range m.frameHashes {
		if now.After(exp) {
			delete(m.frameHashes, k)
		}
	}

	seenLocal := make(map[string]struct{}, len(hashes))
	for _, h := range hashes {
		if h == "" {
			return false
		}
		if _, dup := seenLocal[h]; dup {
			return false
		}
		seenLocal[h] = struct{}{}
		key := userID + ":" + h
		if exp, exists := m.frameHashes[key]; exists && !now.After(exp) {
			return false
		}
	}
	exp := now.Add(ttl)
	for h := range seenLocal {
		m.frameHashes[userID+":"+h] = exp
	}
	return true
}
