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


def needs_renewal(expires_at_iso: str, renew_days: int = 30, now: datetime | None = None) -> bool:
    if not expires_at_iso:
        return False
    exp = datetime.fromisoformat(expires_at_iso.replace("Z", "+00:00"))
    cur = now or datetime.now(timezone.utc)
    return (exp - cur) <= timedelta(days=renew_days)


def write_secret_file(path: Path, contents: str, mode: int = 0o600) -> str:
    path.parent.mkdir(parents=True, exist_ok=True)
    tmp = path.with_suffix(path.suffix + ".tmp")
    tmp.write_text(contents, "utf-8")
    try:
        os.chmod(tmp, mode)
    except OSError:
        pass  # Windows: rely on data_dir ACL
    os.replace(tmp, path)
    return str(path.resolve())
