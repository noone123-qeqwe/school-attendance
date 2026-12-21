package bioerr

import (
	"errors"
	"fmt"
	"net/http"
)

// Code represents a canonical structured biometric verification error code shared
// across the Go backend, Laravel gateway, Web frontend, Android, and iOS clients.
type Code string

const (
	CameraPermissionDenied        Code = "CAMERA_PERMISSION_DENIED"
	CameraNotAvailable            Code = "CAMERA_NOT_AVAILABLE"
	CameraInitializationFailed    Code = "CAMERA_INITIALIZATION_FAILED"
	CameraStreamInterrupted       Code = "CAMERA_STREAM_INTERRUPTED"
	CameraFrameUnavailable        Code = "CAMERA_FRAME_UNAVAILABLE"
	NoFaceDetected                Code = "NO_FACE_DETECTED"
	MultipleFacesDetected         Code = "MULTIPLE_FACES_DETECTED"
	FaceNotCentered               Code = "FACE_NOT_CENTERED"
	FaceTooClose                  Code = "FACE_TOO_CLOSE"
	FaceTooFar                    Code = "FACE_TOO_FAR"
	PoorLighting                  Code = "POOR_LIGHTING"
	FaceImageTooBlurry            Code = "FACE_IMAGE_TOO_BLURRY"
	FaceObstructed                Code = "FACE_OBSTRUCTED"
	FaceGlareDetected             Code = "FACE_GLARE_DETECTED"
	IncompleteCapture             Code = "INCOMPLETE_CAPTURE"
	InsufficientSamples           Code = "INSUFFICIENT_SAMPLES"
	LivenessSessionCreationFailed Code = "LIVENESS_SESSION_CREATION_FAILED"
	LivenessSessionExpired        Code = "LIVENESS_SESSION_EXPIRED"
	LivenessSessionMismatch       Code = "LIVENESS_SESSION_MISMATCH"
	LivenessNetworkTimeout        Code = "LIVENESS_NETWORK_TIMEOUT"
	LivenessMotionRequired        Code = "LIVENESS_MOTION_REQUIRED"
	LivenessRateLimited           Code = "LIVENESS_RATE_LIMITED"
	LivenessVerificationFailed    Code = "LIVENESS_VERIFICATION_FAILED"
	FaceMatchFailed               Code = "FACE_MATCH_FAILED"
	BiometricStorageFailed        Code = "BIOMETRIC_STORAGE_FAILED"
	BackendVerificationError      Code = "BACKEND_VERIFICATION_ERROR"
)

// Error is a structured biometric domain error separating user-safe messages
// from internal diagnostic context (never serialized to client responses).
type Error struct {
	Code       Code   `json:"code"`
	Message    string `json:"message"`
	HTTPStatus int    `json:"-"`
	Retryable  bool   `json:"retryable"`
	Internal   string `json:"-"`
	Cause      error  `json:"-"`
}

func (e *Error) Error() string {
	if e.Internal != "" {
		return fmt.Sprintf("%s: %s (%s)", e.Code, e.Message, e.Internal)
	}
	return fmt.Sprintf("%s: %s", e.Code, e.Message)
}

func (e *Error) Unwrap() error {
	return e.Cause
}

// Descriptor defines default HTTP status, retryability, and user-safe copy.
type Descriptor struct {
	HTTPStatus int
	Retryable  bool
	Message    string
}

var catalog = map[Code]Descriptor{
	CameraPermissionDenied: {
		HTTPStatus: http.StatusForbidden,
		Retryable:  true,
		Message:    "Camera permission was denied. Allow camera access in your device or browser settings and try again.",
	},
	CameraNotAvailable: {
		HTTPStatus: http.StatusBadRequest,
		Retryable:  false,
		Message:    "No compatible front-facing camera was found on this device.",
	},
	CameraInitializationFailed: {
		HTTPStatus: http.StatusBadRequest,
		Retryable:  true,
		Message:    "Could not start the camera. Close other camera apps and try again.",
	},
	CameraStreamInterrupted: {
		HTTPStatus: http.StatusBadRequest,
		Retryable:  true,
		Message:    "The camera video stream was interrupted. Keep the app in the foreground and retry.",
	},
	CameraFrameUnavailable: {
		HTTPStatus: http.StatusBadRequest,
		Retryable:  true,
		Message:    "The camera did not produce live video frames. Restart the camera scan and try again.",
	},
	NoFaceDetected: {
		HTTPStatus: http.StatusUnprocessableEntity,
		Retryable:  true,
		Message:    "No face was detected. Move your face into the frame and look directly at the camera.",
	},
	MultipleFacesDetected: {
		HTTPStatus: http.StatusUnprocessableEntity,
		Retryable:  true,
		Message:    "Multiple faces were detected. Make sure only your face is visible in the frame.",
	},
	FaceNotCentered: {
		HTTPStatus: http.StatusUnprocessableEntity,
		Retryable:  true,
		Message:    "Keep your face centered inside the frame and try again.",
	},
	FaceTooClose: {
		HTTPStatus: http.StatusUnprocessableEntity,
		Retryable:  true,
		Message:    "Move slightly farther away so your full face fits inside the frame.",
	},
	FaceTooFar: {
		HTTPStatus: http.StatusUnprocessableEntity,
		Retryable:  true,
		Message:    "Move slightly closer to the camera so your face is clearly visible.",
	},
	PoorLighting: {
		HTTPStatus: http.StatusUnprocessableEntity,
		Retryable:  true,
		Message:    "Lighting is uneven or too dim. Face an even light source and avoid strong backlight.",
	},
	FaceImageTooBlurry: {
		HTTPStatus: http.StatusUnprocessableEntity,
		Retryable:  true,
		Message:    "The captured image is too blurry. Hold the device steady and let the camera focus.",
	},
	FaceObstructed: {
		HTTPStatus: http.StatusUnprocessableEntity,
		Retryable:  true,
		Message:    "Remove anything covering your eyes, nose, or mouth and check for heavy glare.",
	},
	FaceGlareDetected: {
		HTTPStatus: http.StatusUnprocessableEntity,
		Retryable:  true,
		Message:    "Bright glare was detected on your glasses or face. Tilt your chin slightly down or turn away from direct light and retry.",
	},
	IncompleteCapture: {
		HTTPStatus: http.StatusUnprocessableEntity,
		Retryable:  true,
		Message:    "Live verification capture did not complete. Start a fresh live scan to continue.",
	},
	InsufficientSamples: {
		HTTPStatus: http.StatusUnprocessableEntity,
		Retryable:  true,
		Message:    "All three clear, distinct face samples are required before continuing.",
	},
	LivenessSessionCreationFailed: {
		HTTPStatus: http.StatusServiceUnavailable,
		Retryable:  true,
		Message:    "Could not initialize a live verification session. Retry shortly, use device verification, or ask your teacher for help.",
	},
	LivenessSessionExpired: {
		HTTPStatus: http.StatusUnprocessableEntity,
		Retryable:  true,
		Message:    "Your live verification session expired. Tap Retry to start a fresh session.",
	},
	LivenessSessionMismatch: {
		HTTPStatus: http.StatusForbidden,
		Retryable:  true,
		Message:    "The verification session could not be validated for this account or device. Start a new scan.",
	},
	LivenessNetworkTimeout: {
		HTTPStatus: http.StatusGatewayTimeout,
		Retryable:  true,
		Message:    "Connection timed out while verifying your scan — please check your network and retry.",
	},
	LivenessMotionRequired: {
		HTTPStatus: http.StatusUnprocessableEntity,
		Retryable:  true,
		Message:    "Subtle live movement is required to confirm presence. Look at the camera and blink naturally or gently nod while retrying.",
	},
	LivenessRateLimited: {
		HTTPStatus: http.StatusTooManyRequests,
		Retryable:  true,
		Message:    "Too many verification attempts in a short period. Please wait a moment before trying again.",
	},
	LivenessVerificationFailed: {
		HTTPStatus: http.StatusUnprocessableEntity,
		Retryable:  true,
		Message:    "Live human presence could not be verified. Look directly into the live camera in even lighting without using photos or screens, then retry.",
	},
	FaceMatchFailed: {
		HTTPStatus: http.StatusUnauthorized,
		Retryable:  true,
		Message:    "Your live face did not match the registered biometric profile. Retry in even lighting or use another sign-in method.",
	},
	BiometricStorageFailed: {
		HTTPStatus: http.StatusInternalServerError,
		Retryable:  true,
		Message:    "Your biometric registration could not be saved securely. Please retry.",
	},
	BackendVerificationError: {
		HTTPStatus: http.StatusBadGateway,
		Retryable:  true,
		Message:    "Biometric verification encountered a server error. Please retry shortly.",
	},
}

// New creates a structured biometric error using the canonical descriptor catalog.
func New(code Code, internal string, cause error) *Error {
	desc, ok := catalog[code]
	if !ok {
		desc = catalog[BackendVerificationError]
		code = BackendVerificationError
	}
	return &Error{
		Code:       code,
		Message:    desc.Message,
		HTTPStatus: desc.HTTPStatus,
		Retryable:  desc.Retryable,
		Internal:   internal,
		Cause:      cause,
	}
}

// WithMessage creates a structured error with a tailored safe user-facing message.
func WithMessage(code Code, userMessage, internal string, cause error) *Error {
	err := New(code, internal, cause)
	if userMessage != "" {
		err.Message = userMessage
	}
	return err
}

// As extracts a structured *Error or wraps an arbitrary error as BackendVerificationError.
func As(err error) *Error {
	if err == nil {
		return nil
	}
	var bio *Error
	if errors.As(err, &bio) {
		return bio
	}
	return New(BackendVerificationError, err.Error(), err)
}

// AllCodes returns every canonical structured error code for contract validation.
func AllCodes() []Code {
	return []Code{
		CameraPermissionDenied,
		CameraNotAvailable,
		CameraInitializationFailed,
		CameraStreamInterrupted,
		CameraFrameUnavailable,
		NoFaceDetected,
		MultipleFacesDetected,
		FaceNotCentered,
		FaceTooClose,
		FaceTooFar,
		PoorLighting,
		FaceImageTooBlurry,
		FaceObstructed,
		IncompleteCapture,
		InsufficientSamples,
		LivenessSessionCreationFailed,
		LivenessSessionExpired,
		LivenessSessionMismatch,
		LivenessNetworkTimeout,
		LivenessVerificationFailed,
		FaceMatchFailed,
		BiometricStorageFailed,
		BackendVerificationError,
	}
}
