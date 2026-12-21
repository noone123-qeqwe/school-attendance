package repository

import (
	"context"
	"crypto/sha256"
	"database/sql"
	"encoding/hex"
	"errors"
	"time"

	biocrypto "github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/crypto"
	bioerr "github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/errors"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/models"
)

// SQLSchema defines portable tables for encrypted biometric enrollments and single-use sessions
// isolated from general account profile columns.
const SQLSchema = `
CREATE TABLE IF NOT EXISTS go_biometric_enrollments (
    user_id VARCHAR(64) PRIMARY KEY,
    status VARCHAR(24) NOT NULL,
    provider VARCHAR(32) NOT NULL,
    external_ref_id VARCHAR(128) NOT NULL,
    reference_format VARCHAR(64) NOT NULL,
    encrypted_reference TEXT NOT NULL,
    reference_sha256 VARCHAR(64) NOT NULL,
    sample_count INT NOT NULL DEFAULT 3,
    consent_version VARCHAR(32) NOT NULL,
    consented_at TIMESTAMP NOT NULL,
    liveness_verified_at TIMESTAMP NOT NULL,
    retention_expires_at TIMESTAMP NOT NULL,
    enrolled_at TIMESTAMP NOT NULL,
    updated_at TIMESTAMP NOT NULL,
    revoked_at TIMESTAMP NULL,
    revoked_reason VARCHAR(128) NULL
);`

// SQLEnrollmentRepository persists AES-256-GCM encrypted biometric references via database/sql.
type SQLEnrollmentRepository struct {
	db     *sql.DB
	cipher *biocrypto.Cipher
	memory *MemoryStore
}

// NewSQLEnrollmentRepository wraps a *sql.DB connection with AES-256-GCM encryption at rest.
func NewSQLEnrollmentRepository(db *sql.DB, cipher *biocrypto.Cipher) *SQLEnrollmentRepository {
	return &SQLEnrollmentRepository{
		db:     db,
		cipher: cipher,
		memory: NewMemoryStore(cipher),
	}
}

func (r *SQLEnrollmentRepository) GetActiveEnrollment(ctx context.Context, userID string) (*models.EnrollmentRecord, []byte, error) {
	row := r.db.QueryRowContext(ctx, `
		SELECT user_id, status, provider, external_ref_id, reference_format, encrypted_reference,
		       reference_sha256, sample_count, consent_version, consented_at, liveness_verified_at,
		       retention_expires_at, enrolled_at, updated_at
		FROM go_biometric_enrollments
		WHERE user_id = $1 AND status = $2`,
		userID, string(models.EnrollmentEnrolled),
	)
	var rec models.EnrollmentRecord
	var status string
	if err := row.Scan(
		&rec.UserID, &status, &rec.Provider, &rec.ExternalRefID, &rec.ReferenceFormat,
		&rec.EncryptedReference, &rec.ReferenceSHA256, &rec.SampleCount, &rec.ConsentVersion,
		&rec.ConsentedAt, &rec.LivenessVerifiedAt, &rec.RetentionExpiresAt,
		&rec.EnrolledAt, &rec.UpdatedAt,
	); err != nil {
		if errors.Is(err, sql.ErrNoRows) {
			return nil, nil, nil
		}
		return nil, nil, bioerr.New(bioerr.BiometricStorageFailed, "sql enrollment query failed", err)
	}
	rec.Status = models.EnrollmentStatus(status)
	plaintext, err := r.cipher.Decrypt(rec.EncryptedReference, "user:"+userID)
	if err != nil {
		return nil, nil, bioerr.New(bioerr.BiometricStorageFailed, "failed to decrypt sql biometric reference", err)
	}
	return &rec, plaintext, nil
}

func (r *SQLEnrollmentRepository) SaveEnrollment(ctx context.Context, record *models.EnrollmentRecord, rawReference []byte) error {
	encrypted, err := r.cipher.Encrypt(rawReference, "user:"+record.UserID)
	if err != nil {
		return bioerr.New(bioerr.BiometricStorageFailed, "failed to encrypt biometric reference", err)
	}
	sum := sha256.Sum256(rawReference)
	refHash := hex.EncodeToString(sum[:])
	_, err = r.db.ExecContext(ctx, `
		INSERT INTO go_biometric_enrollments (
			user_id, status, provider, external_ref_id, reference_format, encrypted_reference,
			reference_sha256, sample_count, consent_version, consented_at, liveness_verified_at,
			retention_expires_at, enrolled_at, updated_at, revoked_at, revoked_reason
		) VALUES ($1,$2,$3,$4,$5,$6,$7,$8,$9,$10,$11,$12,$13,$14,NULL,NULL)
		ON CONFLICT (user_id) DO UPDATE SET
			status = EXCLUDED.status,
			provider = EXCLUDED.provider,
			external_ref_id = EXCLUDED.external_ref_id,
			reference_format = EXCLUDED.reference_format,
			encrypted_reference = EXCLUDED.encrypted_reference,
			reference_sha256 = EXCLUDED.reference_sha256,
			sample_count = EXCLUDED.sample_count,
			consent_version = EXCLUDED.consent_version,
			consented_at = EXCLUDED.consented_at,
			liveness_verified_at = EXCLUDED.liveness_verified_at,
			retention_expires_at = EXCLUDED.retention_expires_at,
			enrolled_at = EXCLUDED.enrolled_at,
			updated_at = EXCLUDED.updated_at,
			revoked_at = NULL,
			revoked_reason = NULL`,
		record.UserID, string(models.EnrollmentEnrolled), record.Provider, record.ExternalRefID,
		record.ReferenceFormat, encrypted, refHash, record.SampleCount, record.ConsentVersion,
		record.ConsentedAt.UTC(), record.LivenessVerifiedAt.UTC(), record.RetentionExpiresAt.UTC(),
		record.EnrolledAt.UTC(), record.UpdatedAt.UTC(),
	)
	if err != nil {
		return bioerr.New(bioerr.BiometricStorageFailed, "sql enrollment save failed", err)
	}
	return nil
}

func (r *SQLEnrollmentRepository) RevokeEnrollment(ctx context.Context, userID, reason string, revokedAt time.Time) (*models.EnrollmentRecord, error) {
	existing, _, err := r.GetActiveEnrollment(ctx, userID)
	if err != nil {
		return nil, err
	}
	if existing == nil {
		return nil, nil
	}
	_, err = r.db.ExecContext(ctx, `
		UPDATE go_biometric_enrollments
		SET status = $1, encrypted_reference = '', reference_sha256 = '', revoked_at = $2, revoked_reason = $3, updated_at = $2
		WHERE user_id = $4`,
		string(models.EnrollmentRevoked), revokedAt.UTC(), reason, userID,
	)
	if err != nil {
		return nil, bioerr.New(bioerr.BiometricStorageFailed, "sql enrollment revoke failed", err)
	}
	return existing, nil
}

func (r *SQLEnrollmentRepository) ClaimSampleHashes(ctx context.Context, userID string, hashes []string, ttl time.Duration, now time.Time) bool {
	return r.memory.ClaimSampleHashes(ctx, userID, hashes, ttl, now)
}
