package awsrekognition

import (
	"context"
	"encoding/base64"
	"strings"
	"testing"

	"github.com/aws/aws-sdk-go-v2/aws"
	"github.com/aws/aws-sdk-go-v2/service/rekognition"
	rektypes "github.com/aws/aws-sdk-go-v2/service/rekognition/types"

	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/config"
	bioerr "github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/errors"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/provider"
)

type fakeRekognitionClient struct {
	createOut  *rekognition.CreateFaceLivenessSessionOutput
	createErr  error
	resultsOut *rekognition.GetFaceLivenessSessionResultsOutput
	resultsErr error
	compareOut *rekognition.CompareFacesOutput
	compareErr error
}

func (f *fakeRekognitionClient) CreateFaceLivenessSession(_ context.Context, _ *rekognition.CreateFaceLivenessSessionInput, _ ...func(*rekognition.Options)) (*rekognition.CreateFaceLivenessSessionOutput, error) {
	return f.createOut, f.createErr
}

func (f *fakeRekognitionClient) GetFaceLivenessSessionResults(_ context.Context, _ *rekognition.GetFaceLivenessSessionResultsInput, _ ...func(*rekognition.Options)) (*rekognition.GetFaceLivenessSessionResultsOutput, error) {
	return f.resultsOut, f.resultsErr
}

func (f *fakeRekognitionClient) CompareFaces(_ context.Context, _ *rekognition.CompareFacesInput, _ ...func(*rekognition.Options)) (*rekognition.CompareFacesOutput, error) {
	return f.compareOut, f.compareErr
}

func TestAWSRekognitionAdapter_FullFlow(t *testing.T) {
	refBytes := []byte(strings.Repeat("R", 512))
	client := &fakeRekognitionClient{
		createOut: &rekognition.CreateFaceLivenessSessionOutput{
			SessionId: aws.String("aws-liveness-session-001"),
		},
		resultsOut: &rekognition.GetFaceLivenessSessionResultsOutput{
			SessionId:  aws.String("aws-liveness-session-001"),
			Status:     rektypes.LivenessSessionStatusSucceeded,
			Confidence: aws.Float32(96.4),
			ReferenceImage: &rektypes.AuditImage{
				Bytes: refBytes,
			},
		},
		compareOut: &rekognition.CompareFacesOutput{
			FaceMatches: []rektypes.CompareFacesMatch{
				{Similarity: aws.Float32(97.8)},
			},
		},
	}

	adapter := NewAdapterWithClient(config.AWSRekognitionConfig{
		Region:                 "us-east-1",
		LivenessConfidenceMin:  85.0,
		FaceMatchSimilarityMin: 90.0,
		AuditImagesLimit:       2,
	}, client)

	initRes, err := adapter.CreateEnrollmentSession(context.Background(), "10", "ref-10", "dev-1")
	if err != nil {
		t.Fatalf("CreateEnrollmentSession failed: %v", err)
	}
	if initRes.ProviderSessionID != "aws-liveness-session-001" {
		t.Fatalf("unexpected session id: %s", initRes.ProviderSessionID)
	}
	if initRes.ClientPayload["region"] != "us-east-1" {
		t.Fatalf("expected region in client payload")
	}

	sample := base64.StdEncoding.EncodeToString([]byte(strings.Repeat("S", 256)))
	commit, err := adapter.CompleteEnrollment(context.Background(), provider.LivenessSubmission{
		SessionID:          "enr_1",
		ProviderSessionID:  "aws-liveness-session-001",
		ExternalRefID:      "ref-10",
		SampleImagesBase64: []string{sample},
	})
	if err != nil {
		t.Fatalf("CompleteEnrollment failed: %v", err)
	}
	if !commit.Liveness.Passed || commit.Liveness.Confidence < 96.0 || !commit.Match.Passed {
		t.Fatalf("unexpected commit result: %+v", commit)
	}

	matchRes, err := adapter.MatchRegisteredFace(context.Background(), provider.LivenessSubmission{
		SessionID:         "ver_1",
		ProviderSessionID: "aws-liveness-session-001",
		ExternalRefID:     "ref-10",
	}, refBytes)
	if err != nil {
		t.Fatalf("MatchRegisteredFace failed: %v", err)
	}
	if !matchRes.Evaluation.Passed || matchRes.Evaluation.Similarity < 97.0 {
		t.Fatalf("unexpected match eval: %+v", matchRes)
	}
}

func TestAWSRekognitionAdapter_RejectsUnsupportedRegionExpiredAndLowConfidence(t *testing.T) {
	badRegion := NewAdapterWithClient(config.AWSRekognitionConfig{
		Region: "ap-southeast-1", // Rekognition Face Liveness is not in ap-southeast-1
	}, &fakeRekognitionClient{})
	if badRegion.IsConfigured() {
		t.Fatalf("expected unsupported liveness region to be unconfigured")
	}

	expiredClient := &fakeRekognitionClient{
		resultsOut: &rekognition.GetFaceLivenessSessionResultsOutput{
			Status: rektypes.LivenessSessionStatusExpired,
		},
	}
	adapter := NewAdapterWithClient(config.AWSRekognitionConfig{
		Region:                 "us-east-1",
		LivenessConfidenceMin:  85.0,
		FaceMatchSimilarityMin: 90.0,
	}, expiredClient)

	_, err := adapter.ValidateLivenessResult(context.Background(), provider.LivenessSubmission{
		ProviderSessionID: "sess-expired",
	})
	if bioerr.As(err).Code != bioerr.LivenessSessionExpired {
		t.Fatalf("expected LIVENESS_SESSION_EXPIRED, got %v", err)
	}

	expiredClient.resultsOut = &rekognition.GetFaceLivenessSessionResultsOutput{
		Status:     rektypes.LivenessSessionStatusSucceeded,
		Confidence: aws.Float32(61.2),
		ReferenceImage: &rektypes.AuditImage{
			Bytes: []byte(strings.Repeat("R", 256)),
		},
	}
	_, err = adapter.ValidateLivenessResult(context.Background(), provider.LivenessSubmission{
		ProviderSessionID: "sess-low",
	})
	if bioerr.As(err).Code != bioerr.LivenessVerificationFailed {
		t.Fatalf("expected LIVENESS_VERIFICATION_FAILED, got %v", err)
	}
}

func TestAWSRekognitionAdapter_MatchMustBeTheMainFace(t *testing.T) {
	face := func(size float32) *rektypes.ComparedFace {
		return &rektypes.ComparedFace{BoundingBox: &rektypes.BoundingBox{Width: aws.Float32(size), Height: aws.Float32(size)}}
	}
	reference := []byte(strings.Repeat("R", 256))
	for _, tc := range []struct {
		name    string
		matched *rektypes.ComparedFace
		other   *rektypes.ComparedFace
		pass    bool
	}{
		{"alone without box data", nil, nil, true},
		{"small bystander behind the user", face(0.5), face(0.1), true},
		{"photo of the user beside another live person", face(0.1), face(0.5), false},
		{"two people of similar size", face(0.4), face(0.38), false},
		{"unknown sizes", nil, face(0.1), false},
		{"unknown bystander size", face(0.5), &rektypes.ComparedFace{}, false},
	} {
		t.Run(tc.name, func(t *testing.T) {
			out := &rekognition.CompareFacesOutput{
				FaceMatches: []rektypes.CompareFacesMatch{{Similarity: aws.Float32(99), Face: tc.matched}},
			}
			if tc.other != nil {
				out.UnmatchedFaces = []rektypes.ComparedFace{*tc.other}
			}
			adapter := NewAdapterWithClient(config.AWSRekognitionConfig{
				Region: "us-east-1", LivenessConfidenceMin: 85, FaceMatchSimilarityMin: 90,
			}, &fakeRekognitionClient{
				resultsOut: &rekognition.GetFaceLivenessSessionResultsOutput{
					Status:         rektypes.LivenessSessionStatusSucceeded,
					Confidence:     aws.Float32(97),
					ReferenceImage: &rektypes.AuditImage{Bytes: reference},
				},
				compareOut: out,
			})
			_, err := adapter.MatchRegisteredFace(context.Background(), provider.LivenessSubmission{
				ProviderSessionID: "sess", ExternalRefID: "ref",
			}, reference)
			if tc.pass && err != nil {
				t.Fatalf("expected a match, got %v", err)
			}
			if !tc.pass && (err == nil || bioerr.As(err).Code != bioerr.MultipleFacesDetected) {
				t.Fatalf("expected MULTIPLE_FACES_DETECTED, got %v", err)
			}
		})
	}
}
