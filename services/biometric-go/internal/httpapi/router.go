package httpapi

import (
	"bytes"
	"encoding/json"
	"io"
	"net/http"
	"strings"

	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/auth"
	bioerr "github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/errors"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/provider"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/service"
)

const maxRequestBodyBytes = 12 * 1024 * 1024 // 12 MiB ceiling for 3D FaceScan + 3 quality samples

// Router exposes all centralized Go biometric endpoints with strict HMAC auth and no-store headers.
type Router struct {
	authSvc  *auth.Service
	regSvc   *service.RegistrationService
	verSvc   *service.VerificationService
	provider provider.LivenessProvider
	mux      *http.ServeMux
}

// NewRouter builds the HTTP handler for the centralized Go biometric orchestration API.
func NewRouter(
	authSvc *auth.Service,
	regSvc *service.RegistrationService,
	verSvc *service.VerificationService,
	prov provider.LivenessProvider,
) *Router {
	r := &Router{
		authSvc:  authSvc,
		regSvc:   regSvc,
		verSvc:   verSvc,
		provider: prov,
		mux:      http.NewServeMux(),
	}
	r.registerRoutes()
	return r
}

func (rt *Router) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	w.Header().Set("Cache-Control", "private, no-store, max-age=0")
	w.Header().Set("Pragma", "no-cache")
	w.Header().Set("X-Content-Type-Options", "nosniff")
	rt.mux.ServeHTTP(w, r)
}

func (rt *Router) registerRoutes() {
	rt.mux.HandleFunc("GET /healthz", rt.handleHealth)
	rt.mux.HandleFunc("GET /api/biometrics/face/capabilities", rt.handleCapabilities)
	rt.mux.HandleFunc("POST /api/biometrics/face/enroll/session", rt.handleEnrollSession)
	rt.mux.HandleFunc("POST /api/biometrics/face/enroll/complete", rt.handleEnrollComplete)
	rt.mux.HandleFunc("GET /api/biometrics/face/enroll/status", rt.handleEnrollStatus)
	rt.mux.HandleFunc("POST /api/biometrics/face/verify/session", rt.handleVerifySession)
	rt.mux.HandleFunc("POST /api/biometrics/face/verify/complete", rt.handleVerifyComplete)
	rt.mux.HandleFunc("POST /api/biometrics/face/session/cancel", rt.handleSessionCancel)
	rt.mux.HandleFunc("DELETE /api/biometrics/face/enrollment", rt.handleDeleteEnrollment)
}

func (rt *Router) handleHealth(w http.ResponseWriter, _ *http.Request) {
	writeJSON(w, http.StatusOK, map[string]any{
		"status":              "ok",
		"provider":            rt.provider.Name(),
		"provider_configured": rt.provider.IsConfigured(),
	})
}

func (rt *Router) handleCapabilities(w http.ResponseWriter, r *http.Request) {
	if _, _, ok := rt.authenticate(w, r, false); !ok {
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{
		"success":      true,
		"provider":     rt.provider.Name(),
		"configured":   rt.provider.IsConfigured(),
		"capabilities": rt.provider.Capabilities(),
	})
}

func (rt *Router) handleEnrollSession(w http.ResponseWriter, r *http.Request) {
	principal, body, ok := rt.authenticate(w, r, true)
	if !ok {
		return
	}
	var req service.CreateEnrollSessionRequest
	if !decodeStrictJSON(w, body, &req) {
		return
	}
	resp, err := rt.regSvc.CreateEnrollmentSession(r.Context(), principal, req)
	if err != nil {
		writeError(w, err)
		return
	}
	writeJSON(w, http.StatusOK, resp)
}

func (rt *Router) handleEnrollComplete(w http.ResponseWriter, r *http.Request) {
	principal, body, ok := rt.authenticate(w, r, true)
	if !ok {
		return
	}
	var req service.CompleteEnrollRequest
	if !decodeStrictJSON(w, body, &req) {
		return
	}
	if strings.TrimSpace(req.SessionID) == "" {
		writeError(w, bioerr.New(bioerr.LivenessSessionMismatch, "session_id is required", nil))
		return
	}
	resp, err := rt.regSvc.CompleteEnrollment(r.Context(), principal, req)
	if err != nil {
		writeError(w, err)
		return
	}
	writeJSON(w, http.StatusOK, resp)
}

func (rt *Router) handleEnrollStatus(w http.ResponseWriter, r *http.Request) {
	principal, _, ok := rt.authenticate(w, r, true)
	if !ok {
		return
	}
	resp, err := rt.regSvc.GetEnrollmentStatus(r.Context(), principal)
	if err != nil {
		writeError(w, err)
		return
	}
	writeJSON(w, http.StatusOK, resp)
}

func (rt *Router) handleVerifySession(w http.ResponseWriter, r *http.Request) {
	principal, body, ok := rt.authenticate(w, r, true)
	if !ok {
		return
	}
	var req service.CreateVerifySessionRequest
	if len(bytes.TrimSpace(body)) > 0 {
		if !decodeStrictJSON(w, body, &req) {
			return
		}
	}
	resp, err := rt.verSvc.CreateVerificationSession(r.Context(), principal, req)
	if err != nil {
		writeError(w, err)
		return
	}
	writeJSON(w, http.StatusOK, resp)
}

func (rt *Router) handleVerifyComplete(w http.ResponseWriter, r *http.Request) {
	principal, body, ok := rt.authenticate(w, r, true)
	if !ok {
		return
	}
	var req service.CompleteVerifyRequest
	if !decodeStrictJSON(w, body, &req) {
		return
	}
	if strings.TrimSpace(req.SessionID) == "" {
		writeError(w, bioerr.New(bioerr.LivenessSessionMismatch, "session_id is required", nil))
		return
	}
	resp, err := rt.verSvc.CompleteVerification(r.Context(), principal, req)
	if err != nil {
		writeError(w, err)
		return
	}
	writeJSON(w, http.StatusOK, resp)
}

func (rt *Router) handleSessionCancel(w http.ResponseWriter, r *http.Request) {
	principal, body, ok := rt.authenticate(w, r, true)
	if !ok {
		return
	}
	var req service.CancelSessionRequest
	if !decodeStrictJSON(w, body, &req) {
		return
	}
	if strings.TrimSpace(req.SessionID) == "" {
		writeError(w, bioerr.New(bioerr.LivenessSessionMismatch, "session_id is required", nil))
		return
	}
	if err := rt.verSvc.CancelSession(r.Context(), principal, req); err != nil {
		writeError(w, err)
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{
		"success":    true,
		"session_id": req.SessionID,
		"status":     "cancelled",
	})
}

func (rt *Router) handleDeleteEnrollment(w http.ResponseWriter, r *http.Request) {
	principal, body, ok := rt.authenticate(w, r, true)
	if !ok {
		return
	}
	var payload struct {
		Reason string `json:"reason"`
	}
	if len(bytes.TrimSpace(body)) > 0 {
		_ = json.Unmarshal(body, &payload)
	}
	if err := rt.regSvc.RevokeEnrollment(r.Context(), principal, payload.Reason); err != nil {
		writeError(w, err)
		return
	}
	writeJSON(w, http.StatusOK, map[string]any{
		"success":  true,
		"enrolled": false,
		"status":   "revoked",
		"message":  "Your biometric face enrollment has been permanently revoked and deleted.",
	})
}

func (rt *Router) authenticate(w http.ResponseWriter, r *http.Request, requireUser bool) (*auth.Principal, []byte, bool) {
	limited := io.LimitReader(r.Body, maxRequestBodyBytes+1)
	body, err := io.ReadAll(limited)
	if err != nil {
		writeError(w, bioerr.New(bioerr.BackendVerificationError, "failed to read request body", err))
		return nil, nil, false
	}
	if len(body) > maxRequestBodyBytes {
		errResp := bioerr.WithMessage(bioerr.IncompleteCapture, "Biometric payload exceeds size limit.", "body exceeds maxRequestBodyBytes", nil)
		errResp.HTTPStatus = http.StatusRequestEntityTooLarge
		writeError(w, errResp)
		return nil, nil, false
	}
	principal, err := rt.authSvc.VerifyRequest(r, body, requireUser)
	if err != nil {
		errResp := bioerr.WithMessage(bioerr.LivenessSessionMismatch, "Unauthorized biometric service request.", err.Error(), err)
		errResp.HTTPStatus = http.StatusUnauthorized
		writeError(w, errResp)
		return nil, nil, false
	}
	return principal, body, true
}

func decodeStrictJSON(w http.ResponseWriter, body []byte, dst any) bool {
	if len(bytes.TrimSpace(body)) == 0 {
		writeError(w, bioerr.New(bioerr.IncompleteCapture, "empty request body", nil))
		return false
	}
	dec := json.NewDecoder(bytes.NewReader(body))
	dec.DisallowUnknownFields()
	if err := dec.Decode(dst); err != nil {
		errResp := bioerr.WithMessage(
			bioerr.IncompleteCapture,
			"Invalid biometric verification payload.",
			"json decode error: "+err.Error(),
			err,
		)
		errResp.HTTPStatus = http.StatusBadRequest
		writeError(w, errResp)
		return false
	}
	return true
}

func writeError(w http.ResponseWriter, err error) {
	bio := bioerr.As(err)
	writeJSON(w, bio.HTTPStatus, map[string]any{
		"success":   false,
		"code":      bio.Code,
		"message":   bio.Message,
		"retryable": bio.Retryable,
	})
}

func writeJSON(w http.ResponseWriter, status int, payload any) {
	w.Header().Set("Content-Type", "application/json; charset=utf-8")
	w.WriteHeader(status)
	_ = json.NewEncoder(w).Encode(payload)
}
