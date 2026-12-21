package main

import (
	"context"
	"log/slog"
	"net/http"
	"os"
	"os/signal"
	"syscall"
	"time"

	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/audit"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/auth"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/config"
	biocrypto "github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/crypto"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/httpapi"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/provider"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/provider/awsrekognition"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/provider/facetec"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/repository"
	"github.com/noone123-qeqwe/school-attendance/services/biometric-go/internal/service"
)

func main() {
	logger := slog.New(slog.NewJSONHandler(os.Stdout, &slog.HandlerOptions{Level: slog.LevelInfo}))
	cfg, err := config.Load()
	if err != nil {
		logger.Error("biometric service configuration failed", "error", err)
		os.Exit(1)
	}

	cipher, err := biocrypto.NewCipher(cfg.EncryptionMasterKey, "biometric-enrollment-storage")
	if err != nil {
		logger.Error("biometric cipher initialization failed", "error", err)
		os.Exit(1)
	}

	store := repository.NewMemoryStore(cipher)
	auditLog := audit.NewLogger(cfg.AuditHMACSecret, 500)
	authSvc := auth.NewService(cfg.InternalSharedSecret, cfg.ClockSkewTolerance)

	var prov provider.LivenessProvider
	switch cfg.Provider {
	case config.ProviderAWSRekognition:
		prov = awsrekognition.NewAdapter(context.Background(), cfg.AWSRekognition)
	default:
		prov = facetec.NewAdapter(cfg.FaceTec, nil)
	}

	regSvc := service.NewRegistrationService(cfg, prov, store, store, auditLog)
	verSvc := service.NewVerificationService(cfg, prov, store, store, auditLog)
	router := httpapi.NewRouter(authSvc, regSvc, verSvc, prov)

	server := &http.Server{
		Addr:              cfg.ListenAddr,
		Handler:           router,
		ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout:       20 * time.Second,
		WriteTimeout:      30 * time.Second,
		IdleTimeout:       60 * time.Second,
	}

	go func() {
		logger.Info("starting centralized Go biometric service",
			"addr", cfg.ListenAddr,
			"provider", prov.Name(),
			"provider_configured", prov.IsConfigured(),
		)
		if err := server.ListenAndServe(); err != nil && err != http.ErrServerClosed {
			logger.Error("biometric server stopped unexpectedly", "error", err)
			os.Exit(1)
		}
	}()

	stop := make(chan os.Signal, 1)
	signal.Notify(stop, syscall.SIGINT, syscall.SIGTERM)
	<-stop

	ctx, cancel := context.WithTimeout(context.Background(), 10*time.Second)
	defer cancel()
	if err := server.Shutdown(ctx); err != nil {
		logger.Error("graceful shutdown failed", "error", err)
	}
}
