package awsrekognition

import (
	"context"
	"encoding/base64"
	"errors"
	"fmt"
	"strings"

	"github.com/aws/aws-sdk-go-v2/aws"
	awsconfig "github.com/aws/aws-sdk-go-v2/config"
	"github.com/aws/aws-sdk-go-v2/service/rekognition"
	rektypes "github.com/aws/aws-sdk-go-v2/service/rekognition/types"

	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/config"
	bioerr "github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/errors"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/models"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/provider"
)

const (
	ProviderName    = "aws_rekognition"
	ReferenceFormat = "aws-rekognition-ref-jpeg-v1"
)

// SupportedLivenessRegions lists documented AWS regions supporting Amazon Rekognition Face Liveness.
var SupportedLivenessRegions = map[string]bool{
	"us-east-1":      true,
	"us-west-2":      true,
	"eu-west-1":      true,
	"ap-northeast-1": true,
	"ap-south-1":     true,
}

// Client abstracts the AWS SDK for Go v2 Rekognition client methods used by this adapter.
type Client interface {
	CreateFaceLivenessSession(ctx context.Context, params *rekognition.CreateFaceLivenessSessionInput, optFns ...func(*rekognition.Options)) (*rekognition.CreateFaceLivenessSessionOutput, error)
	GetFaceLivenessSessionResults(ctx context.Context, params *rekognition.GetFaceLivenessSessionResultsInput, optFns ...func(*rekognition.Options)) (*rekognition.GetFaceLivenessSessionResultsOutput, error)
	CompareFaces(ctx context.Context, params *rekognition.CompareFacesInput, optFns ...func(*rekognition.Options)) (*rekognition.CompareFacesOutput, error)
}

// Adapter integrates the Go biometric orchestration service with Amazon Rekognition Face Liveness
// and CompareFaces via AWS SDK for Go v2.
type Adapter struct {
	cfg        config.AWSRekognitionConfig
	client     Client
	configured bool
}

// NewAdapter initializes the AWS SDK for Go v2 Rekognition adapter.
// If AWS credentials or a valid Face Liveness region are not configured, IsConfigured() returns false
// and every liveness operation fails closed with structured errors.
func NewAdapter(ctx context.Context, cfg config.AWSRekognitionConfig) *Adapter {
	adapter := &Adapter{cfg: cfg}
	if cfg.Region == "" || !SupportedLivenessRegions[cfg.Region] {
		return adapter
	}
	awsCfg, err := awsconfig.LoadDefaultConfig(ctx, awsconfig.WithRegion(cfg.Region))
	if err != nil {
		return adapter
	}
	creds, err := awsCfg.Credentials.Retrieve(ctx)
	if err != nil || !creds.HasKeys() {
		return adapter
	}
	adapter.client = rekognition.NewFromConfig(awsCfg)
	adapter.configured = true
	return adapter
}

// NewAdapterWithClient constructs an adapter using an explicit Rekognition client (for tests/DI).
func NewAdapterWithClient(cfg config.AWSRekognitionConfig, client Client) *Adapter {
	configured := client != nil && cfg.Region != "" && SupportedLivenessRegions[cfg.Region]
	return &Adapter{
		cfg:        cfg,
		client:     client,
		configured: configured,
	}
}

func (a *Adapter) Name() string {
	return ProviderName
}

func (a *Adapter) IsConfigured() bool {
	return a.configured && a.client != nil
}

// Capabilities exposes ONLY safe client metadata (region and thresholds — never AWS keys).
func (a *Adapter) Capabilities() map[string]any {
	return map[string]any{
		"provider":                   ProviderName,
		"configured":                 a.IsConfigured(),
		"liveness_mode":              "aws_rekognition_streaming",
		"supported_platforms":        []string{"web_amplify_liveness", "android_amplify_liveness", "ios_amplify_liveness"},
		"region":                     a.cfg.Region,
		"region_supported":           SupportedLivenessRegions[a.cfg.Region],
		"liveness_confidence_min":    a.cfg.LivenessConfidenceMin,
		"face_match_similarity_min":  a.cfg.FaceMatchSimilarityMin,
	}
}

// CreateEnrollmentSession creates a fresh Amazon Rekognition Face Liveness session.
func (a *Adapter) CreateEnrollmentSession(ctx context.Context, userID, externalRefID, deviceID string) (*provider.ProviderSessionInit, error) {
	return a.createSession(ctx, "enroll", externalRefID)
}

// CreateVerificationSession creates a fresh Amazon Rekognition Face Liveness session for sign-in/attendance.
func (a *Adapter) CreateVerificationSession(ctx context.Context, userID, externalRefID, deviceID string) (*provider.ProviderSessionInit, error) {
	return a.createSession(ctx, "verify", externalRefID)
}

func (a *Adapter) createSession(ctx context.Context, mode, externalRefID string) (*provider.ProviderSessionInit, error) {
	if !a.IsConfigured() {
		return nil, bioerr.WithMessage(
			bioerr.LivenessSessionCreationFailed,
			"Amazon Rekognition Face Liveness is not yet configured on this server. Contact your administrator or use device verification.",
			fmt.Sprintf("aws rekognition unconfigured (region=%q supported=%v)", a.cfg.Region, SupportedLivenessRegions[a.cfg.Region]),
			nil,
		)
	}

	settings := &rektypes.CreateFaceLivenessSessionRequestSettings{
		AuditImagesLimit: aws.Int32(a.cfg.AuditImagesLimit),
	}
	if a.cfg.S3OutputBucket != "" {
		settings.OutputConfig = &rektypes.LivenessOutputConfig{
			S3Bucket:    aws.String(a.cfg.S3OutputBucket),
			S3KeyPrefix: aws.String(a.cfg.S3OutputPrefix),
		}
	}
	input := &rekognition.CreateFaceLivenessSessionInput{
		Settings: settings,
	}
	if a.cfg.KMSKeyID != "" {
		input.KmsKeyId = aws.String(a.cfg.KMSKeyID)
	}

	out, err := a.client.CreateFaceLivenessSession(ctx, input)
	if err != nil {
		return nil, mapAWSError(bioerr.LivenessSessionCreationFailed, "CreateFaceLivenessSession failed", err)
	}
	if out == nil || out.SessionId == nil || strings.TrimSpace(*out.SessionId) == "" {
		return nil, bioerr.New(bioerr.LivenessSessionCreationFailed, "CreateFaceLivenessSession returned empty SessionId", nil)
	}

	return &provider.ProviderSessionInit{
		Provider:          ProviderName,
		ProviderSessionID: *out.SessionId,
		ExternalRefID:     externalRefID,
		ClientPayload: map[string]any{
			"sdk":        "aws_rekognition",
			"mode":       mode,
			"session_id": *out.SessionId,
			"region":     a.cfg.Region,
		},
	}, nil
}

// ValidateLivenessResult retrieves authoritative results from GetFaceLivenessSessionResults and
// enforces backend-controlled status & confidence thresholds.
func (a *Adapter) ValidateLivenessResult(ctx context.Context, sub provider.LivenessSubmission) (*provider.LivenessResult, error) {
	if !a.IsConfigured() {
		return nil, bioerr.New(bioerr.LivenessSessionCreationFailed, "aws rekognition not configured", nil)
	}
	sessionID := strings.TrimSpace(sub.ProviderSessionID)
	if sessionID == "" {
		return nil, bioerr.New(bioerr.LivenessSessionMismatch, "missing aws rekognition session id", nil)
	}

	out, err := a.client.GetFaceLivenessSessionResults(ctx, &rekognition.GetFaceLivenessSessionResultsInput{
		SessionId: aws.String(sessionID),
	})
	if err != nil {
		return nil, mapAWSError(bioerr.BackendVerificationError, "GetFaceLivenessSessionResults failed", err)
	}
	if out == nil {
		return nil, bioerr.New(bioerr.BackendVerificationError, "nil GetFaceLivenessSessionResults output", nil)
	}

	switch out.Status {
	case rektypes.LivenessSessionStatusExpired:
		return nil, bioerr.New(bioerr.LivenessSessionExpired, "aws liveness session expired", nil)
	case rektypes.LivenessSessionStatusCreated, rektypes.LivenessSessionStatusInProgress:
		return nil, bioerr.New(bioerr.IncompleteCapture, fmt.Sprintf("aws liveness session status=%s", out.Status), nil)
	case rektypes.LivenessSessionStatusFailed:
		return nil, bioerr.New(bioerr.LivenessVerificationFailed, "aws liveness session status=FAILED", nil)
	case rektypes.LivenessSessionStatusSucceeded:
		// proceed to confidence evaluation
	default:
		return nil, bioerr.New(bioerr.BackendVerificationError, fmt.Sprintf("unknown aws liveness status=%s", out.Status), nil)
	}

	confidence := float64(aws.ToFloat32(out.Confidence))
	if confidence < a.cfg.LivenessConfidenceMin {
		return nil, bioerr.New(
			bioerr.LivenessVerificationFailed,
			fmt.Sprintf("aws liveness confidence %.2f below threshold %.2f", confidence, a.cfg.LivenessConfidenceMin),
			nil,
		)
	}

	var refBytes []byte
	if out.ReferenceImage != nil && len(out.ReferenceImage.Bytes) > 0 {
		refBytes = append([]byte(nil), out.ReferenceImage.Bytes...)
	}
	if len(refBytes) == 0 {
		return nil, bioerr.New(bioerr.IncompleteCapture, "aws liveness returned no reference image bytes", nil)
	}

	return &provider.LivenessResult{
		Evaluation: models.LivenessEvaluation{
			Passed:      true,
			Provider:    ProviderName,
			Status:      string(out.Status),
			Confidence:  confidence,
			Threshold:   a.cfg.LivenessConfidenceMin,
			ReferenceID: sessionID,
		},
		ReferenceImageBytes: refBytes,
		ReferenceFormat:     ReferenceFormat,
		ProviderRefID:       sessionID,
	}, nil
}

// RetrieveReferenceImage extracts the liveness-verified reference image from Rekognition.
func (a *Adapter) RetrieveReferenceImage(ctx context.Context, sub provider.LivenessSubmission) ([]byte, error) {
	res, err := a.ValidateLivenessResult(ctx, sub)
	if err != nil {
		return nil, err
	}
	return res.ReferenceImageBytes, nil
}

// CompleteEnrollment verifies live Rekognition liveness, cross-matches the returned ReferenceImage
// against any reviewed enrollment samples via CompareFaces, and returns the reference bytes to encrypt.
func (a *Adapter) CompleteEnrollment(ctx context.Context, sub provider.LivenessSubmission) (*provider.EnrollmentCommitResult, error) {
	liveness, err := a.ValidateLivenessResult(ctx, sub)
	if err != nil {
		return nil, err
	}

	matchEval := models.MatchEvaluation{
		Evaluated:   false,
		Passed:      true,
		Provider:    ProviderName,
		Threshold:   a.cfg.FaceMatchSimilarityMin,
		ReferenceID: sub.ExternalRefID,
	}

	// Cross-check the live liveness ReferenceImage against all reviewed enrollment samples so a
	// different person cannot substitute samples or sessions during registration.
	if len(sub.SampleImagesBase64) > 0 {
		weakest := 100.0
		for idx, sampleB64 := range sub.SampleImagesBase64 {
			sampleBytes, decErr := decodeImageBase64(sampleB64)
			if decErr != nil || len(sampleBytes) < 128 {
				return nil, bioerr.New(bioerr.InsufficientSamples, fmt.Sprintf("corrupted enrollment sample %d", idx), decErr)
			}
			sim, cmpErr := a.compareTwoFaces(ctx, liveness.ReferenceImageBytes, sampleBytes)
			if cmpErr != nil {
				return nil, cmpErr
			}
			if sim < weakest {
				weakest = sim
			}
		}
		matchEval.Evaluated = true
		matchEval.Passed = true
		matchEval.Similarity = weakest
	}

	return &provider.EnrollmentCommitResult{
		ExternalRefID:       sub.ExternalRefID,
		ReferenceFormat:     ReferenceFormat,
		EncryptedPayloadRaw: liveness.ReferenceImageBytes,
		Liveness:            liveness.Evaluation,
		Match:               matchEval,
	}, nil
}

// MatchRegisteredFace independently evaluates live Rekognition Face Liveness AND compares
// the returned live ReferenceImage against the user's decrypted stored biometric reference.
func (a *Adapter) MatchRegisteredFace(ctx context.Context, sub provider.LivenessSubmission, referenceBytes []byte) (*provider.MatchResult, error) {
	if len(referenceBytes) < 128 {
		return nil, bioerr.New(bioerr.BiometricStorageFailed, "stored reference image missing or corrupted", nil)
	}
	liveness, err := a.ValidateLivenessResult(ctx, sub)
	if err != nil {
		return nil, err
	}

	similarity, err := a.compareTwoFaces(ctx, referenceBytes, liveness.ReferenceImageBytes)
	if err != nil {
		return &provider.MatchResult{
			Evaluation: models.MatchEvaluation{
				Evaluated:   true,
				Passed:      false,
				Provider:    ProviderName,
				Similarity:  similarity,
				Threshold:   a.cfg.FaceMatchSimilarityMin,
				ReferenceID: sub.ExternalRefID,
			},
		}, err
	}

	return &provider.MatchResult{
		Evaluation: models.MatchEvaluation{
			Evaluated:   true,
			Passed:      true,
			Provider:    ProviderName,
			Similarity:  similarity,
			Threshold:   a.cfg.FaceMatchSimilarityMin,
			ReferenceID: sub.ExternalRefID,
		},
	}, nil
}

func (a *Adapter) compareTwoFaces(ctx context.Context, sourceBytes, targetBytes []byte) (float64, error) {
	out, err := a.client.CompareFaces(ctx, &rekognition.CompareFacesInput{
		SourceImage:         &rektypes.Image{Bytes: sourceBytes},
		TargetImage:         &rektypes.Image{Bytes: targetBytes},
		SimilarityThreshold: aws.Float32(float32(a.cfg.FaceMatchSimilarityMin)),
		QualityFilter:       rektypes.QualityFilterAuto,
	})
	if err != nil {
		return 0, mapAWSError(bioerr.BackendVerificationError, "Rekognition CompareFaces failed", err)
	}
	if out == nil || len(out.FaceMatches) == 0 {
		return 0, bioerr.New(bioerr.FaceMatchFailed, "CompareFaces found no matching face above threshold", nil)
	}
	if !matchIsMainFace(out) {
		return 0, bioerr.New(bioerr.MultipleFacesDetected, "CompareFaces matched a face that is not clearly the main face in the target frame", nil)
	}
	best := float64(aws.ToFloat32(out.FaceMatches[0].Similarity))
	if best < a.cfg.FaceMatchSimilarityMin {
		return best, bioerr.New(bioerr.FaceMatchFailed, fmt.Sprintf("CompareFaces similarity %.2f < %.2f", best, a.cfg.FaceMatchSimilarityMin), nil)
	}
	return best, nil
}

// matchIsMainFace reports whether the matched face is clearly the largest one in the target image.
// Liveness is proven for the person in front of the camera. Without this check, a photo of the
// enrolled user held beside a different live person could satisfy the comparison.
func matchIsMainFace(out *rekognition.CompareFacesOutput) bool {
	if len(out.FaceMatches) == 1 && len(out.UnmatchedFaces) == 0 {
		return true
	}
	if out.FaceMatches[0].Face == nil {
		return false
	}
	// A small bystander in a busy classroom is acceptable. A face of similar size is ambiguous.
	limit := boxArea(out.FaceMatches[0].Face.BoundingBox) / 2
	if limit <= 0 {
		return false
	}
	others := append([]rektypes.ComparedFace(nil), out.UnmatchedFaces...)
	for _, match := range out.FaceMatches[1:] {
		if match.Face == nil {
			return false
		}
		others = append(others, *match.Face)
	}
	for _, face := range others {
		if area := boxArea(face.BoundingBox); area <= 0 || area > limit {
			return false
		}
	}
	return true
}

func boxArea(box *rektypes.BoundingBox) float64 {
	if box == nil {
		return 0
	}
	return float64(aws.ToFloat32(box.Width)) * float64(aws.ToFloat32(box.Height))
}

func (a *Adapter) CancelVerificationSession(_ context.Context, _ string) error {
	// Rekognition Face Liveness sessions are server-expired automatically (~3 minutes) and single-use.
	return nil
}

func (a *Adapter) RevokeBiometricEnrollment(_ context.Context, _ string) error {
	// Reference images are stored encrypted in our BiometricDataRepository (not Rekognition Collections),
	// so deleting the repository record permanently destroys the biometric reference.
	return nil
}

func mapAWSError(fallback bioerr.Code, msg string, err error) *bioerr.Error {
	if errors.Is(err, context.DeadlineExceeded) || strings.Contains(strings.ToLower(err.Error()), "timeout") {
		return bioerr.New(bioerr.LivenessNetworkTimeout, msg, err)
	}
	var sessionNotFound *rektypes.SessionNotFoundException
	if errors.As(err, &sessionNotFound) {
		return bioerr.New(bioerr.LivenessSessionExpired, msg, err)
	}
	var invalidParam *rektypes.InvalidParameterException
	if errors.As(err, &invalidParam) {
		return bioerr.New(bioerr.NoFaceDetected, msg, err)
	}
	return bioerr.New(fallback, msg, err)
}

func decodeImageBase64(raw string) ([]byte, error) {
	cleaned := strings.TrimSpace(raw)
	if idx := strings.Index(cleaned, ","); idx != -1 && strings.HasPrefix(cleaned[:idx], "data:image/") {
		cleaned = cleaned[idx+1:]
	}
	return base64.StdEncoding.DecodeString(cleaned)
}
