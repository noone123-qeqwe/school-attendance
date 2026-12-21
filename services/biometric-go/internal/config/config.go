package config

import (
	"crypto/sha256"
	"encoding/base64"
	"fmt"
	"os"
	"strconv"
	"strings"
	"time"
)

// ProviderName identifies the single active biometric liveness provider.
type ProviderName string

const (
	ProviderFaceTec        ProviderName = "facetec"
	ProviderAWSRekognition ProviderName = "aws_rekognition"
)

// Config holds server-side configuration for the centralized Go biometric service.
// All provider secrets and encryption keys remain strictly server-side.
type Config struct {
	ListenAddr            string
	Environment           string
	Provider              ProviderName
	InternalSharedSecret  string
	EncryptionMasterKey   []byte
	SessionTTL            time.Duration
	ClockSkewTolerance    time.Duration
	RetentionDays         int
	RequestTimeout        time.Duration
	RequiredSampleCount   int
	AuditHMACSecret       string
	DatabaseDSN           string
	FaceTec               FaceTecConfig
	AWSRekognition        AWSRekognitionConfig
}

// FaceTecConfig configures communication with a self-hosted FaceTec Server Core.
type FaceTecConfig struct {
	ServerBaseURL             string
	DeviceKeyIdentifier       string
	ServerAPIKey              string
	PublicFaceScanEncryptKey  string
	ProductionKeyText         string
	MinMatchLevel             int
	ExternalRefPrefix         string
	RequestTimeout            time.Duration
}

// AWSRekognitionConfig configures Amazon Rekognition Face Liveness via AWS SDK for Go v2.
type AWSRekognitionConfig struct {
	Region                   string
	LivenessConfidenceMin    float64
	FaceMatchSimilarityMin   float64
	AuditImagesLimit         int32
	S3OutputBucket           string
	S3OutputPrefix           string
	KMSKeyID                 string
	RequestTimeout           time.Duration
}

// Load reads and validates configuration from environment variables.
func Load() (*Config, error) {
	provider := ProviderName(strings.ToLower(strings.TrimSpace(getEnv("BIOMETRIC_LIVENESS_PROVIDER", string(ProviderFaceTec)))))
	if provider != ProviderFaceTec && provider != ProviderAWSRekognition {
		return nil, fmt.Errorf("unsupported BIOMETRIC_LIVENESS_PROVIDER %q (expected %q or %q)", provider, ProviderFaceTec, ProviderAWSRekognition)
	}

	env := strings.ToLower(strings.TrimSpace(getEnv("BIOMETRIC_ENV", "production")))
	sharedSecret := strings.TrimSpace(os.Getenv("BIOMETRIC_INTERNAL_SHARED_SECRET"))
	if sharedSecret == "" {
		if env == "development" || env == "test" {
			sharedSecret = "dev-only-insecure-change-me"
		} else {
			return nil, fmt.Errorf("BIOMETRIC_INTERNAL_SHARED_SECRET is required in %s", env)
		}
	}

	masterKey, err := parseMasterKey(strings.TrimSpace(os.Getenv("BIOMETRIC_ENCRYPTION_KEY")), env)
	if err != nil {
		return nil, err
	}

	sessionTTLSec := getEnvInt("BIOMETRIC_SESSION_TTL_SECONDS", 120)
	if sessionTTLSec < 30 || sessionTTLSec > 600 {
		return nil, fmt.Errorf("BIOMETRIC_SESSION_TTL_SECONDS must be between 30 and 600")
	}

	reqTimeoutSec := getEnvInt("BIOMETRIC_PROVIDER_TIMEOUT_SECONDS", 15)
	if reqTimeoutSec < 3 || reqTimeoutSec > 60 {
		reqTimeoutSec = 15
	}

	auditSecret := strings.TrimSpace(os.Getenv("BIOMETRIC_AUDIT_HMAC_SECRET"))
	if auditSecret == "" {
		sum := sha256.Sum256(append([]byte("audit:"), masterKey...))
		auditSecret = base64.StdEncoding.EncodeToString(sum[:])
	}

	cfg := &Config{
		ListenAddr:           getEnv("BIOMETRIC_LISTEN_ADDR", "127.0.0.1:8090"),
		Environment:          env,
		Provider:             provider,
		InternalSharedSecret: sharedSecret,
		EncryptionMasterKey:  masterKey,
		SessionTTL:           time.Duration(sessionTTLSec) * time.Second,
		ClockSkewTolerance:   time.Duration(getEnvInt("BIOMETRIC_AUTH_CLOCK_SKEW_SECONDS", 60)) * time.Second,
		RetentionDays:        getEnvInt("BIOMETRIC_RETENTION_DAYS", 365),
		RequestTimeout:       time.Duration(reqTimeoutSec) * time.Second,
		RequiredSampleCount:  3,
		AuditHMACSecret:      auditSecret,
		DatabaseDSN:          strings.TrimSpace(os.Getenv("BIOMETRIC_DATABASE_DSN")),
		FaceTec: FaceTecConfig{
			ServerBaseURL:            strings.TrimRight(strings.TrimSpace(os.Getenv("FACETEC_SERVER_BASE_URL")), "/"),
			DeviceKeyIdentifier:      strings.TrimSpace(os.Getenv("FACETEC_DEVICE_KEY_IDENTIFIER")),
			ServerAPIKey:             strings.TrimSpace(os.Getenv("FACETEC_SERVER_API_KEY")),
			PublicFaceScanEncryptKey: strings.TrimSpace(os.Getenv("FACETEC_PUBLIC_FACESCAN_ENCRYPTION_KEY")),
			ProductionKeyText:        strings.TrimSpace(os.Getenv("FACETEC_PRODUCTION_KEY_TEXT")),
			MinMatchLevel:            getEnvInt("FACETEC_MIN_MATCH_LEVEL", 6),
			ExternalRefPrefix:        getEnv("FACETEC_EXTERNAL_REF_PREFIX", "school_att_v1_"),
			RequestTimeout:           time.Duration(reqTimeoutSec) * time.Second,
		},
		AWSRekognition: AWSRekognitionConfig{
			Region:                 strings.TrimSpace(getEnv("AWS_REKOGNITION_REGION", os.Getenv("AWS_DEFAULT_REGION"))),
			LivenessConfidenceMin:  getEnvFloat("AWS_REKOGNITION_LIVENESS_MIN_CONFIDENCE", 85.0),
			FaceMatchSimilarityMin: getEnvFloat("AWS_REKOGNITION_FACE_MATCH_MIN_SIMILARITY", 90.0),
			AuditImagesLimit:       int32(getEnvInt("AWS_REKOGNITION_AUDIT_IMAGES_LIMIT", 2)),
			S3OutputBucket:         strings.TrimSpace(os.Getenv("AWS_REKOGNITION_OUTPUT_BUCKET")),
			S3OutputPrefix:         strings.TrimSpace(os.Getenv("AWS_REKOGNITION_OUTPUT_PREFIX")),
			KMSKeyID:               strings.TrimSpace(os.Getenv("AWS_REKOGNITION_KMS_KEY_ID")),
			RequestTimeout:         time.Duration(reqTimeoutSec) * time.Second,
		},
	}

	if cfg.FaceTec.MinMatchLevel < 1 || cfg.FaceTec.MinMatchLevel > 15 {
		cfg.FaceTec.MinMatchLevel = 6
	}
	if cfg.AWSRekognition.LivenessConfidenceMin < 50 || cfg.AWSRekognition.LivenessConfidenceMin > 99.9 {
		cfg.AWSRekognition.LivenessConfidenceMin = 85.0
	}
	if cfg.AWSRekognition.FaceMatchSimilarityMin < 70 || cfg.AWSRekognition.FaceMatchSimilarityMin > 99.9 {
		cfg.AWSRekognition.FaceMatchSimilarityMin = 90.0
	}
	if cfg.AWSRekognition.AuditImagesLimit < 0 || cfg.AWSRekognition.AuditImagesLimit > 4 {
		cfg.AWSRekognition.AuditImagesLimit = 2
	}

	return cfg, nil
}

func parseMasterKey(raw, env string) ([]byte, error) {
	if raw == "" {
		if env == "development" || env == "test" {
			sum := sha256.Sum256([]byte("biometric-go-dev-ephemeral-key"))
			return sum[:], nil
		}
		return nil, fmt.Errorf("BIOMETRIC_ENCRYPTION_KEY is required in %s", env)
	}
	raw = strings.TrimPrefix(raw, "base64:")
	decoded, err := base64.StdEncoding.DecodeString(raw)
	if err == nil && len(decoded) >= 32 {
		return decoded[:32], nil
	}
	if len(raw) >= 32 {
		sum := sha256.Sum256([]byte(raw))
		return sum[:], nil
	}
	return nil, fmt.Errorf("BIOMETRIC_ENCRYPTION_KEY must be at least 32 bytes (or base64-encoded 32+ bytes)")
}

func getEnv(key, fallback string) string {
	if val := os.Getenv(key); strings.TrimSpace(val) != "" {
		return strings.TrimSpace(val)
	}
	return fallback
}

func getEnvInt(key string, fallback int) int {
	raw := strings.TrimSpace(os.Getenv(key))
	if raw == "" {
		return fallback
	}
	v, err := strconv.Atoi(raw)
	if err != nil {
		return fallback
	}
	return v
}

func getEnvFloat(key string, fallback float64) float64 {
	raw := strings.TrimSpace(os.Getenv(key))
	if raw == "" {
		return fallback
	}
	v, err := strconv.ParseFloat(raw, 64)
	if err != nil {
		return fallback
	}
	return v
}
