package audit

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/hex"
	"log/slog"
	"os"
	"sync"
	"time"
)

// Event represents a privacy-safe biometric audit log record.
// Raw biometric data, raw images, encryption keys, and credentials must NEVER appear here.
type Event struct {
	Timestamp     time.Time `json:"timestamp"`
	RequestID     string    `json:"request_id,omitempty"`
	EventType     string    `json:"event_type"`
	Outcome       string    `json:"outcome"` // success | failure | cancelled
	UserID        string    `json:"user_id,omitempty"`
	SessionID     string    `json:"session_id,omitempty"`
	Provider      string    `json:"provider,omitempty"`
	Purpose       string    `json:"purpose,omitempty"`
	DeviceHash    string    `json:"device_hash,omitempty"`
	ClientIPHash  string    `json:"client_ip_hash,omitempty"`
	LivenessPass  *bool     `json:"liveness_passed,omitempty"`
	MatchPass     *bool     `json:"match_passed,omitempty"`
	ErrorCode     string    `json:"error_code,omitempty"`
	DiagnosticRef string    `json:"diagnostic_ref,omitempty"`
}

// Logger emits structured JSON audit logs and retains an optional bounded in-memory ring for tests.
type Logger struct {
	hmacKey []byte
	slog    *slog.Logger
	mu      sync.Mutex
	recent  []Event
	maxKeep int
}

// NewLogger creates a structured JSON audit logger.
func NewLogger(hmacSecret string, maxKeep int) *Logger {
	if maxKeep <= 0 {
		maxKeep = 200
	}
	return &Logger{
		hmacKey: []byte(hmacSecret),
		slog:    slog.New(slog.NewJSONHandler(os.Stdout, &slog.HandlerOptions{Level: slog.LevelInfo})),
		recent:  make([]Event, 0, maxKeep),
		maxKeep: maxKeep,
	}
}

// Record logs an audit event with privacy-preserving HMAC hashing of IP and device identifiers.
func (l *Logger) Record(ev Event, rawDeviceID, rawClientIP string) {
	if ev.Timestamp.IsZero() {
		ev.Timestamp = time.Now().UTC()
	}
	if rawDeviceID != "" {
		ev.DeviceHash = l.hashIdentifier("dev:" + rawDeviceID)
	}
	if rawClientIP != "" {
		ev.ClientIPHash = l.hashIdentifier("ip:" + rawClientIP)
	}

	l.mu.Lock()
	if len(l.recent) >= l.maxKeep {
		copy(l.recent, l.recent[1:])
		l.recent[len(l.recent)-1] = ev
	} else {
		l.recent = append(l.recent, ev)
	}
	l.mu.Unlock()

	attrs := []any{
		"audit_type", "biometric",
		"event_type", ev.EventType,
		"outcome", ev.Outcome,
		"user_id", ev.UserID,
		"session_id", ev.SessionID,
		"provider", ev.Provider,
		"purpose", ev.Purpose,
		"device_hash", ev.DeviceHash,
		"client_ip_hash", ev.ClientIPHash,
		"error_code", ev.ErrorCode,
		"request_id", ev.RequestID,
	}
	if ev.LivenessPass != nil {
		attrs = append(attrs, "liveness_passed", *ev.LivenessPass)
	}
	if ev.MatchPass != nil {
		attrs = append(attrs, "match_passed", *ev.MatchPass)
	}
	l.slog.Info("biometric_audit_event", attrs...)
}

// Recent returns a copy of the recent in-memory audit events.
func (l *Logger) Recent() []Event {
	l.mu.Lock()
	defer l.mu.Unlock()
	out := make([]Event, len(l.recent))
	copy(out, l.recent)
	return out
}

func (l *Logger) hashIdentifier(value string) string {
	mac := hmac.New(sha256.New, l.hmacKey)
	_, _ = mac.Write([]byte(value))
	return hex.EncodeToString(mac.Sum(nil))[:32]
}
