package biocrypto

import (
	"bytes"
	"crypto/sha256"
	"testing"
)

func TestCipher_RoundTripAndAADTampingProtection(t *testing.T) {
	key := sha256.Sum256([]byte("super-secret-master-key-for-biometrics-32b"))
	c, err := NewCipher(key[:], "biometric-ref")
	if err != nil {
		t.Fatalf("NewCipher failed: %v", err)
	}

	plain := []byte("sensitive-biometric-reference-bytes-12345")
	enc, err := c.Encrypt(plain, "user:42")
	if err != nil {
		t.Fatalf("Encrypt failed: %v", err)
	}
	if bytes.Contains([]byte(enc), plain) {
		t.Fatalf("plaintext leaked inside ciphertext")
	}

	dec, err := c.Decrypt(enc, "user:42")
	if err != nil {
		t.Fatalf("Decrypt failed: %v", err)
	}
	if !bytes.Equal(dec, plain) {
		t.Fatalf("decrypted bytes mismatch")
	}

	// Cross-user AAD substitution MUST fail authentication.
	if _, err := c.Decrypt(enc, "user:99"); err == nil {
		t.Fatalf("expected AAD mismatch to fail GCM decryption")
	}
}
