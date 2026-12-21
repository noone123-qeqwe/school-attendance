package biocrypto

import (
	"crypto/aes"
	"crypto/cipher"
	"crypto/hmac"
	"crypto/rand"
	"crypto/sha256"
	"encoding/base64"
	"errors"
	"fmt"
	"io"
	"strings"
)

const ciphertextPrefix = "v1:aes256gcm:"

// Cipher encrypts and decrypts sensitive biometric references at rest using AES-256-GCM
// with a domain-separated subkey derived via HKDF-style HMAC-SHA256.
type Cipher struct {
	aead cipher.AEAD
}

// NewCipher builds an AES-256-GCM cipher from a 32+ byte master key and domain context.
func NewCipher(masterKey []byte, domain string) (*Cipher, error) {
	if len(masterKey) < 32 {
		return nil, errors.New("master key must be at least 32 bytes")
	}
	subkey := deriveKey(masterKey, domain)
	block, err := aes.NewCipher(subkey)
	if err != nil {
		return nil, fmt.Errorf("aes cipher init: %w", err)
	}
	aead, err := cipher.NewGCM(block)
	if err != nil {
		return nil, fmt.Errorf("gcm init: %w", err)
	}
	return &Cipher{aead: aead}, nil
}

// Encrypt encrypts plaintext bound to additional authenticated data (e.g., userID).
func (c *Cipher) Encrypt(plaintext []byte, aad string) (string, error) {
	nonce := make([]byte, c.aead.NonceSize())
	if _, err := io.ReadFull(rand.Reader, nonce); err != nil {
		return "", fmt.Errorf("nonce generation: %w", err)
	}
	sealed := c.aead.Seal(nonce, nonce, plaintext, []byte(aad))
	return ciphertextPrefix + base64.StdEncoding.EncodeToString(sealed), nil
}

// Decrypt authenticates and decrypts ciphertext bound to the expected AAD.
func (c *Cipher) Decrypt(encoded string, aad string) ([]byte, error) {
	if !strings.HasPrefix(encoded, ciphertextPrefix) {
		return nil, errors.New("unsupported ciphertext format")
	}
	raw, err := base64.StdEncoding.DecodeString(strings.TrimPrefix(encoded, ciphertextPrefix))
	if err != nil {
		return nil, fmt.Errorf("base64 decode: %w", err)
	}
	nonceSize := c.aead.NonceSize()
	if len(raw) < nonceSize+c.aead.Overhead() {
		return nil, errors.New("ciphertext too short")
	}
	nonce, ciphertext := raw[:nonceSize], raw[nonceSize:]
	plaintext, err := c.aead.Open(nil, nonce, ciphertext, []byte(aad))
	if err != nil {
		return nil, fmt.Errorf("gcm decrypt: %w", err)
	}
	return plaintext, nil
}

func deriveKey(master []byte, domain string) []byte {
	mac := hmac.New(sha256.New, master)
	_, _ = mac.Write([]byte("smart-attendance-biometric-v1|"))
	_, _ = mac.Write([]byte(domain))
	return mac.Sum(nil)
}
