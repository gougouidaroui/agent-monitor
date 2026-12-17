"""Client key/CSR generation and certificate storage for mTLS (cross-platform, pure cryptography)."""
from __future__ import annotations

import os
from datetime import datetime, timedelta, timezone
from pathlib import Path

from cryptography import x509
from cryptography.hazmat.primitives import hashes, serialization
from cryptography.hazmat.primitives.asymmetric import ec
from cryptography.x509.oid import NameOID


def generate_key_and_csr(common_name: str) -> tuple[str, str]:
    """Generate an ECDSA P-256 private key and PKCS#10 CSR PEM. The private key stays on this machine."""
    key = ec.generate_private_key(ec.SECP256R1())
    csr = (
        x509.CertificateSigningRequestBuilder()
        .subject_name(x509.Name([x509.NameAttribute(NameOID.COMMON_NAME, common_name[:64])]))
        .sign(key, hashes.SHA256())
    )
    key_pem = key.private_bytes(
        serialization.Encoding.PEM,
        serialization.PrivateFormat.PKCS8,
        serialization.NoEncryption(),
    ).decode("ascii")
    csr_pem = csr.public_bytes(serialization.Encoding.PEM).decode("ascii")
    return key_pem, csr_pem


def cert_expires_at(cert_pem: str) -> datetime:
    cert = x509.load_pem_x509_certificate(cert_pem.encode("ascii"))
    return cert.not_valid_after_utc


def verify_cert_matches_key(cert_pem: str, key_pem: str) -> datetime:
    """Validate cert PEM and ensure its public key matches key_pem. Returns cert expiry."""
    cert = x509.load_pem_x509_certificate(cert_pem.encode("ascii"))
    key = serialization.load_pem_private_key(key_pem.encode("ascii"), password=None)
    cert_pub = cert.public_key().public_bytes(
        serialization.Encoding.PEM, serialization.PublicFormat.SubjectPublicKeyInfo
    )
    key_pub = key.public_key().public_bytes(
        serialization.Encoding.PEM, serialization.PublicFormat.SubjectPublicKeyInfo
    )
    if cert_pub != key_pub:
        raise ValueError("client certificate public key does not match private key")
    return cert.not_valid_after_utc


def needs_renewal(expires_at_iso: str, renew_days: int = 30, now: datetime | None = None) -> bool:
    if not expires_at_iso:
        return False
    exp = datetime.fromisoformat(expires_at_iso.replace("Z", "+00:00"))
    cur = now or datetime.now(timezone.utc)
    return (exp - cur) <= timedelta(days=renew_days)


def write_secret_file(path: Path, contents: str, mode: int = 0o600) -> str:
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(path.suffix + ".tmp")
    fd = os.open(tmp, os.O_WRONLY | os.O_CREAT | os.O_TRUNC, mode)
    try:
        try:
            os.chmod(fd, mode)
        except OSError:
            pass  # Windows: rely on data_dir ACL
        with os.fdopen(fd, "w", encoding="utf-8") as fh:
            fh.write(contents)
    except Exception:
        try:
            os.unlink(tmp)
        except OSError:
            pass
        raise
    os.replace(tmp, path)
    return str(path.resolve())
