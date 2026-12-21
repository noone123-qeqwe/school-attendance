package auth

import (
	"bytes"
	"net/http"
	"net/http/httptest"
	"strconv"
	"testing"
	"time"
)

func TestAuthService_VerifiesHMACAndBlocksReplayAndTampering(t *testing.T) {
	secret := "shared-hmac-secret-32-characters!!"
	svc := NewService(secret, 60*time.Second)

	body := []byte(`{"consent_accepted":true}`)
	ts := strconv.FormatInt(time.Now().UTC().Unix(), 10)
	nonce := "0123456789abcdef0123456789abcdef"
	sig := ComputeSignature([]byte(secret), http.MethodPost, "/api/biometrics/face/enroll/session", ts, nonce, "42", "dev-1", body)

	req := httptest.NewRequest(http.MethodPost, "/api/biometrics/face/enroll/session", bytes.NewReader(body))
	req.Header.Set(HeaderTimestamp, ts)
	req.Header.Set(HeaderNonce, nonce)
	req.Header.Set(HeaderSignature, sig)
	req.Header.Set(HeaderUserID, "42")
	req.Header.Set(HeaderDeviceID, "dev-1")

	p, err := svc.VerifyRequest(req, body, true)
	if err != nil || p.UserID != "42" || p.DeviceID != "dev-1" {
		t.Fatalf("expected valid auth, got p=%+v err=%v", p, err)
	}

	// Replaying the exact same signed request MUST fail.
	if _, err := svc.VerifyRequest(req, body, true); err == nil {
		t.Fatalf("expected replayed nonce to be rejected")
	}

	// Tampered body with fresh nonce MUST fail signature verification.
	req2 := httptest.NewRequest(http.MethodPost, "/api/biometrics/face/enroll/session", bytes.NewReader([]byte(`{"consent_accepted":false}`)))
	req2.Header.Set(HeaderTimestamp, ts)
	req2.Header.Set(HeaderNonce, "fedcba9876543210fedcba9876543210")
	req2.Header.Set(HeaderSignature, sig)
	req2.Header.Set(HeaderUserID, "42")
	req2.Header.Set(HeaderDeviceID, "dev-1")
	if _, err := svc.VerifyRequest(req2, []byte(`{"consent_accepted":false}`), true); err == nil {
		t.Fatalf("expected tampered body signature mismatch to be rejected")
	}
}
