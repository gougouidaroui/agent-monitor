from datetime import datetime, timedelta, timezone
from pathlib import Path
import os

from cryptography import x509

from lanmon_agent.config import Config, Identity
from lanmon_agent.pki import generate_key_and_csr, needs_renewal, write_secret_file
from lanmon_agent.service import enroll, maybe_renew_cert
from lanmon_agent.transport import Reply


def _make_fake_ca():
    from cryptography.hazmat.primitives import hashes, serialization
    from cryptography.hazmat.primitives.asymmetric import ec
    from cryptography.x509.oid import NameOID

    ca_key = ec.generate_private_key(ec.SECP256R1())
    now = datetime.now(timezone.utc)
    ca_name = x509.Name([x509.NameAttribute(NameOID.COMMON_NAME, "CA")])
    ca_cert = (
        x509.CertificateBuilder()
        .subject_name(ca_name).issuer_name(ca_name).public_key(ca_key.public_key())
        .serial_number(x509.random_serial_number())
        .not_valid_before(now - timedelta(minutes=1))
        .not_valid_after(now + timedelta(days=3650))
        .sign(ca_key, hashes.SHA256())
    )
    ca_pem = ca_cert.public_bytes(serialization.Encoding.PEM).decode("ascii")

    def sign_csr(csr_pem: str, cn: str, days: int, *, wrong_key: bool = False) -> str:
        csr = x509.load_pem_x509_csr(csr_pem.encode("ascii"))
        pub = ec.generate_private_key(ec.SECP256R1()).public_key() if wrong_key else csr.public_key()
        name = x509.Name([x509.NameAttribute(NameOID.COMMON_NAME, cn)])
        cert = (
            x509.CertificateBuilder()
            .subject_name(name).issuer_name(ca_name).public_key(pub)
            .serial_number(x509.random_serial_number())
            .not_valid_before(now - timedelta(minutes=1))
            .not_valid_after(now + timedelta(days=days))
            .sign(ca_key, hashes.SHA256())
        )
        return cert.public_bytes(serialization.Encoding.PEM).decode("ascii")

    return ca_pem, sign_csr


def test_generate_key_and_csr():
    key_pem, csr_pem = generate_key_and_csr("my-machine-id")
    assert "BEGIN PRIVATE KEY" in key_pem
    csr = x509.load_pem_x509_csr(csr_pem.encode("ascii"))
    assert csr.is_signature_valid
    cn = csr.subject.get_attributes_for_oid(x509.NameOID.COMMON_NAME)[0].value
    assert cn == "my-machine-id"


def test_write_secret_file_mode(tmp_path):
    p = tmp_path / "secret.key"
    write_secret_file(p, "secret", mode=0o600)
    if os.name == "posix":
        assert (p.stat().st_mode & 0o777) == 0o600


def test_needs_renewal():
    now = datetime(2026, 12, 1, 12, 0, tzinfo=timezone.utc)
    far = (now + timedelta(days=60)).strftime("%Y-%m-%dT%H:%M:%SZ")
    soon = (now + timedelta(days=10)).strftime("%Y-%m-%dT%H:%M:%SZ")
    assert needs_renewal("", 30, now) is False
    assert needs_renewal(far, 30, now) is False
    assert needs_renewal(soon, 30, now) is True


def test_enroll_and_renew_save_certs_atomically(tmp_path, monkeypatch):
    ca_pem, sign_csr = _make_fake_ca()
    posted = []

    class FakeTransport:
        def __init__(self):
            self.tls_updates = []

        def post(self, path, body):
            posted.append((path, body))
            if path == "/api/v1/enroll":
                return Reply(201, {
                    "agent_id": "agent-uuid-1",
                    "agent_token": "agt_tok",
                    "client_cert": sign_csr(body["csr"], "agent-uuid-1", days=5),
                    "ca_cert": ca_pem,
                })
            assert path == "/api/v1/cert/renew"
            return Reply(200, {
                "client_cert": sign_csr(body["csr"], "agent-uuid-1", days=90),
                "ca_cert": ca_pem,
            })

        def set_tls(self, **kw):
            self.tls_updates.append(kw)

        def close(self):
            pass

    ft = FakeTransport()
    monkeypatch.setattr("lanmon_agent.service.make_transport", lambda cfg, ident=None: ft)

    cfg = Config(server_url="https://monitor.lan", enrollment_token="enr_1", data_dir=tmp_path / "data")
    ident = enroll(cfg)
    assert "csr" in posted[0][1]
    old_key = Path(ident.key_file)
    old_cert = Path(ident.cert_file)
    assert old_key.exists()
    assert old_cert.exists()
    assert (tmp_path / "data" / "certs" / "ca.crt").exists()

    # 5 days < 30 days -> triggers renewal
    assert maybe_renew_cert(cfg, ident, ft) is True
    assert posted[1][0] == "/api/v1/cert/renew"
    assert len(ft.tls_updates) == 1
    reloaded = Identity.load(cfg.data_dir)
    assert reloaded is not None
    assert Path(reloaded.key_file).exists()
    assert Path(reloaded.cert_file).exists()
    assert not needs_renewal(reloaded.cert_expires_at, 30)


def test_renew_rejects_mismatched_cert_and_throttles_retries(tmp_path, monkeypatch):
    ca_pem, sign_csr = _make_fake_ca()
    calls = []

    class BadRenewTransport:
        def post(self, path, body):
            calls.append(path)
            if path == "/api/v1/enroll":
                return Reply(201, {
                    "agent_id": "agent-uuid-2",
                    "agent_token": "agt_tok",
                    "client_cert": sign_csr(body["csr"], "agent-uuid-2", days=5),
                    "ca_cert": ca_pem,
                })
            return Reply(200, {
                "client_cert": sign_csr(body["csr"], "agent-uuid-2", days=90, wrong_key=True),
                "ca_cert": ca_pem,
            })

        def set_tls(self, **kw):
            raise AssertionError("set_tls must not be called on mismatched cert")

        def close(self):
            pass

    ft = BadRenewTransport()
    monkeypatch.setattr("lanmon_agent.service.make_transport", lambda cfg, ident=None: ft)
    cfg = Config(server_url="https://monitor.lan", enrollment_token="enr_1", data_dir=tmp_path / "data")
    ident = enroll(cfg)
    orig_cert = ident.cert_file
    orig_key = ident.key_file

    state: dict[str, float] = {}
    assert maybe_renew_cert(cfg, ident, ft, retry_state=state, retry_cooldown_s=3600.0) is False
    assert ident.cert_file == orig_cert and ident.key_file == orig_key
    assert Path(orig_cert).exists() and Path(orig_key).exists()
    # Second call immediately after must be skipped due to cooldown
    assert maybe_renew_cert(cfg, ident, ft, retry_state=state, retry_cooldown_s=3600.0) is False
    assert calls.count("/api/v1/cert/renew") == 1
