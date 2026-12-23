FROM golang:1.26-alpine AS builder
WORKDIR /src
COPY go.mod go.sum* ./
RUN go mod download
COPY . .
RUN CGO_ENABLED=0 GOOS=linux go build -trimpath -ldflags="-s -w" -o /out/biometric-server ./cmd/biometric-server

FROM alpine:3.21
RUN apk add --no-cache ca-certificates tzdata && adduser -D -H -u 10001 biometric
USER biometric
WORKDIR /app
COPY --from=builder /out/biometric-server /app/biometric-server
EXPOSE 8090
ENTRYPOINT ["/app/biometric-server"]
