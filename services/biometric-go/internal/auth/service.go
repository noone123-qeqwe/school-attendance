package auth

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"net/http"
	"strconv"
	"strings"
	"sync"
	"time"
)

const (
	HeaderTimestamp = "X-Biometric-Service-Timestamp"
	HeaderNonce     = "X-Biometric-Service-Nonce"
	HeaderSignature = "X-Biometric-Service-Signature"
	HeaderUserID    = "X-Biometric-User-ID"
	HeaderUserRole  = "X-Biometric-User-Role"
	HeaderDeviceID  = "X-Biometric-Device-ID"
	HeaderRequestID = "X-Request-ID"
)

// Principal represents the authenticated account and device context verified from the
// signed request between the Laravel gateway / API edge and the centralized Go backend.
type Principal struct {
	UserID    string
	UserRole  string
	DeviceID  string
	ClientIP  string
	RequestID string
}

// Service verifies signed service-to-service requests and blocks signature replays.
type Service struct {
	secret        []byte
	maxClockSkew  time.Duration
	now           func() time.Time
	mu            sync.Mutex
	seenNonces    map[string]time.Time
}

// NewService constructs an authentication & replay-protection verifier.
func NewService(sharedSecret string, maxClockSkew time.Duration) *Service {
	if maxClockSkew <= 0 {
		maxClockSkew = 60 * time.Second
	}
	return &Service{
		secret:       []byte(sharedSecret),
		maxClockSkew: maxClockSkew,
		now:          func() time.Time { return time.Now().UTC() },
		seenNonces:   make(map[string]time.Time),
	}
}

// ComputeSignature computes HMAC-SHA256 over method, path, timestamp, nonce, userID, deviceID, and bodySHA256.
func ComputeSignature(secret []byte, method, path, timestamp, nonce, userID, deviceID string, body []byte) string {
	bodySum := sha256.Sum256(body)
	canonical := strings.Join([]string{
		strings.ToUpper(method),
		path,
		timestamp,
		nonce,
		userID,
		deviceID,
		hex.EncodeToString(bodySum[:]),
	}, "\n")
	mac := hmac.New(sha256.New, secret)
	_, _ = mac.Write([]byte(canonical))
	return hex.EncodeToString(mac.Sum(nil))
}

// VerifyRequest authenticates the request signature, timestamp window, and single-use nonce.
func (s *Service) VerifyRequest(r *http.Request, body []byte, requireUser bool) (*Principal, error) {
	tsStr := strings.TrimSpace(r.Header.Get(HeaderTimestamp))
	nonce := strings.TrimSpace(r.Header.Get(HeaderNonce))
	sig := strings.TrimSpace(r.Header.Get(HeaderSignature))
	userID := strings.TrimSpace(r.Header.Get(HeaderUserID))
	userRole := strings.TrimSpace(r.Header.Get(HeaderUserRole))
	deviceID := strings.TrimSpace(r.Header.Get(HeaderDeviceID))

	if tsStr == "" || nonce == "" || sig == "" {
		return nil, errors.New("missing service authentication headers")
	}
	if len(nonce) < 16 || len(nonce) > 128 {
		return nil, errors.New("invalid request nonce length")
	}
	ts, err := strconv.ParseInt(tsStr, 10, 64)
	if err != nil {
		return nil, errors.New("invalid timestamp header")
	}
	now := s.now()
	delta := now.Sub(time.Unix(ts, 0))
	if delta < 0 {
		delta = -delta
	}
	if delta > s.maxClockSkew {
		return nil, fmt.Errorf("request timestamp outside allowed skew (%s)", s.maxClockSkew)
	}

	if requireUser && userID == "" {
		return nil, errors.New("authenticated user identity is required")
	}

	expected := ComputeSignature(s.secret, r.Method, r.URL.Path, tsStr, nonce, userID, deviceID, body)
	if !hmac.Equal([]byte(strings.ToLower(sig)), []byte(expected)) {
		return nil, errors.New("invalid service request signature")
	}

	if err := s.consumeNonce(nonce, now); err != nil {
		return nil, err
	}

	return &Principal{
		UserID:    userID,
		UserRole:  userRole,
		DeviceID:  deviceID,
		ClientIP:  clientIP(r),
		RequestID: strings.TrimSpace(r.Header.Get(HeaderRequestID)),
	}, nil
}

func (s *Service) consumeNonce(nonce string, now time.Time) error {
	s.mu.Lock()
	defer s.mu.Unlock()
	for k, exp := range s.seenNonces {
		if now.After(exp) {
			delete(s.seenNonces, k)
		}
	}
	if _, exists := s.seenNonces[nonce]; exists {
		return errors.New("replayed request nonce")
	}
	s.seenNonces[nonce] = now.Add(s.maxClockSkew * 2)
	return nil
}

func clientIP(r *http.Request) string {
	if cf := strings.TrimSpace(r.Header.Get("CF-Connecting-IP")); cf != "" {
		return cf
	}
	if xff := strings.TrimSpace(r.Header.Get("X-Forwarded-For")); xff != "" {
		if idx := strings.Index(xff, ","); idx > 0 {
			return strings.TrimSpace(xff[:idx])
		}
		return xff
	}
	return r.RemoteAddr
}
