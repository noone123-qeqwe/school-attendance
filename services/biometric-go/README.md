# Centralized Go Biometric Orchestration Service

Centralized Go (Golang) backend for face biometric enrollment, genuine live liveness orchestration, 1:1 face matching, single-use session management, AES-256-GCM reference encryption, and privacy-preserving audit logging.

## Supported Liveness Providers (Select ONE per Deployment)

1. **FaceTec 3D Liveness SDK (`BIOMETRIC_LIVENESS_PROVIDER=facetec`)** — Primary recommended provider.
   - Communicates server-to-server with your private **FaceTec Server Core** (`/session-token`, `/enrollment-3d`, `/match-3d-3d`, `/liveness-3d`, `/match-3d-2d`, `/3d-db/delete`).
   - Required env vars: `FACETEC_SERVER_BASE_URL`, `FACETEC_DEVICE_KEY_IDENTIFIER`, `FACETEC_PUBLIC_FACESCAN_ENCRYPTION_KEY`, optional `FACETEC_SERVER_API_KEY`, `FACETEC_PRODUCTION_KEY_TEXT`.
2. **Amazon Rekognition Face Liveness (`BIOMETRIC_LIVENESS_PROVIDER=aws_rekognition`)** — Alternative provider.
   - Uses official **AWS SDK for Go v2** (`CreateFaceLivenessSession`, `GetFaceLivenessSessionResults`, `CompareFaces`).
   - Required env vars: `AWS_REKOGNITION_REGION` (must be a Rekognition Face Liveness supported region such as `us-east-1`, `us-west-2`, `eu-west-1`, `ap-northeast-1`, `ap-south-1`), plus standard AWS credentials (`AWS_ACCESS_KEY_ID`, `AWS_SECRET_ACCESS_KEY`, or IAM role).

## Endpoints

- `GET    /healthz`
- `GET    /api/biometrics/face/capabilities`
- `POST   /api/biometrics/face/enroll/session`
- `POST   /api/biometrics/face/enroll/complete`
- `GET    /api/biometrics/face/enroll/status`
- `POST   /api/biometrics/face/verify/session`
- `POST   /api/biometrics/face/verify/complete`
- `POST   /api/biometrics/face/session/cancel`
- `DELETE /api/biometrics/face/enrollment`

All `/api/biometrics/*` requests require HMAC-SHA256 service authentication headers (`X-Biometric-Service-Timestamp`, `X-Biometric-Service-Nonce`, `X-Biometric-Service-Signature`, `X-Biometric-User-ID`, `X-Biometric-Device-ID`).

## Running Tests

```bash
cd services/biometric-go
go test -race -v ./...
```
