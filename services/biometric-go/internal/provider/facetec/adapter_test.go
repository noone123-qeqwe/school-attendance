package facetec

import (
	"context"
	"encoding/base64"
	"encoding/json"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"
	"time"

	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/config"
	bioerr "github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/errors"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/provider"
)

func TestFaceTecAdapter_EnrollmentAndMatch3D3D(t *testing.T) {
	var seenHeaders http.Header
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		seenHeaders = r.Header.Clone()
		w.Header().Set("Content-Type", "application/json")
		switch r.URL.Path {
		case "/session-token":
			_ = json.NewEncoder(w).Encode(map[string]any{"success": true, "sessionToken": "ft-session-123"})
		case "/enrollment-3d":
			_ = json.NewEncoder(w).Encode(map[string]any{
				"success": true, "wasProcessed": true, "livenessProven": true, "scanResultBlob": "blob-enr",
			})
		case "/match-3d-2d":
			_ = json.NewEncoder(w).Encode(map[string]any{
				"success": true, "wasProcessed": true, "matchLevel": 8,
			})
		case "/match-3d-3d":
			_ = json.NewEncoder(w).Encode(map[string]any{
				"success": true, "wasProcessed": true, "livenessProven": true, "matchLevel": 10, "scanResultBlob": "blob-ver",
			})
		case "/3d-db/delete":
			_ = json.NewEncoder(w).Encode(map[string]any{"success": true})
		default:
			http.NotFound(w, r)
		}
	}))
	defer srv.Close()

	adapter := NewAdapter(config.FaceTecConfig{
		ServerBaseURL:            srv.URL,
		DeviceKeyIdentifier:      "dev-key-public-id",
		ServerAPIKey:             "server-only-secret",
		PublicFaceScanEncryptKey: "-----BEGIN PUBLIC KEY-----\nPUB\n-----END PUBLIC KEY-----",
		MinMatchLevel:            6,
		RequestTimeout:           5 * time.Second,
	}, srv.Client())

	initRes, err := adapter.CreateEnrollmentSession(context.Background(), "42", "school_att_v1_user42", "dev-1")
	if err != nil {
		t.Fatalf("CreateEnrollmentSession failed: %v", err)
	}
	if initRes.ProviderSessionID != "ft-session-123" {
		t.Fatalf("unexpected session token: %s", initRes.ProviderSessionID)
	}
	// Ensure server-only API key is NEVER leaked into client_payload.
	rawClient, _ := json.Marshal(initRes.ClientPayload)
	if strings.Contains(string(rawClient), "server-only-secret") {
		t.Fatalf("server secret leaked in client payload!")
	}
	if seenHeaders.Get("X-Server-Key") != "server-only-secret" {
		t.Fatalf("expected server key header to be sent server-to-server")
	}

	sample := base64.StdEncoding.EncodeToString([]byte(strings.Repeat("J", 256)))
	commit, err := adapter.CompleteEnrollment(context.Background(), provider.LivenessSubmission{
		SessionID:             "enr_1",
		ProviderSessionID:     "ft-session-123",
		ExternalRefID:         "school_att_v1_user42",
		FaceScanBase64:        "ZmFjZXNjYW4tM2Q=",
		AuditTrailImageBase64: sample,
		SampleImagesBase64:    []string{sample},
	})
	if err != nil {
		t.Fatalf("CompleteEnrollment failed: %v", err)
	}
	if !commit.Liveness.Passed || !commit.Match.Passed || commit.Match.MatchLevel != 8 {
		t.Fatalf("unexpected commit result: %+v", commit)
	}

	matchRes, err := adapter.MatchRegisteredFace(context.Background(), provider.LivenessSubmission{
		SessionID:         "ver_1",
		ProviderSessionID: "ft-session-123",
		ExternalRefID:     "school_att_v1_user42",
		FaceScanBase64:    "ZmFjZXNjYW4tM2Q=",
	}, nil)
	if err != nil {
		t.Fatalf("MatchRegisteredFace failed: %v", err)
	}
	if !matchRes.Evaluation.Passed || matchRes.Evaluation.MatchLevel != 10 {
		t.Fatalf("unexpected match eval: %+v", matchRes)
	}

	if err := adapter.RevokeBiometricEnrollment(context.Background(), "school_att_v1_user42"); err != nil {
		t.Fatalf("RevokeBiometricEnrollment failed: %v", err)
	}
}

func TestFaceTecAdapter_RejectsStaticPhotoWithoutFaceScan(t *testing.T) {
	adapter := NewAdapter(config.FaceTecConfig{
		ServerBaseURL:       "http://127.0.0.1:1",
		DeviceKeyIdentifier: "dev-key",
		MinMatchLevel:       6,
	}, nil)

	_, err := adapter.CompleteEnrollment(context.Background(), provider.LivenessSubmission{
		SessionID:             "enr_static",
		ExternalRefID:         "school_att_v1_user42",
		AuditTrailImageBase64: base64.StdEncoding.EncodeToString([]byte(strings.Repeat("A", 200))),
		// FaceScanBase64 intentionally empty (static photo only!)
	})
	bio := bioerr.As(err)
	if bio == nil || bio.Code != bioerr.LivenessVerificationFailed {
		t.Fatalf("expected LIVENESS_VERIFICATION_FAILED for static photo, got %v", err)
	}
}

func TestFaceTecAdapter_RejectsFailedLivenessAndLowMatchLevel(t *testing.T) {
	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		switch r.URL.Path {
		case "/enrollment-3d":
			_ = json.NewEncoder(w).Encode(map[string]any{"success": false, "wasProcessed": true, "livenessProven": false})
		case "/match-3d-3d":
			_ = json.NewEncoder(w).Encode(map[string]any{"success": true, "wasProcessed": true, "livenessProven": true, "matchLevel": 2})
		}
	}))
	defer srv.Close()

	adapter := NewAdapter(config.FaceTecConfig{
		ServerBaseURL:       srv.URL,
		DeviceKeyIdentifier: "dev-key",
		MinMatchLevel:       6,
	}, srv.Client())

	_, err := adapter.CompleteEnrollment(context.Background(), provider.LivenessSubmission{
		ExternalRefID:  "ref-1",
		FaceScanBase64: "ZmFjZQ==",
	})
	if bioerr.As(err).Code != bioerr.LivenessVerificationFailed {
		t.Fatalf("expected LIVENESS_VERIFICATION_FAILED, got %v", err)
	}

	_, err = adapter.MatchRegisteredFace(context.Background(), provider.LivenessSubmission{
		ExternalRefID:  "ref-1",
		FaceScanBase64: "ZmFjZQ==",
	}, nil)
	if bioerr.As(err).Code != bioerr.FaceMatchFailed {
		t.Fatalf("expected FACE_MATCH_FAILED, got %v", err)
	}
}
