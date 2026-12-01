from datetime import datetime, timedelta, timezone

from cryptography import x509

from lanmon_agent.config import Config, Identity
from lanmon_agent.pki import generate_key_and_csr, needs_renewal
from lanmon_agent.service import enroll, maybe_renew_cert
from lanmon_agent.transport import Reply


def test_generate_key_and_csr():
    key_pem, csr_pem = generate_key_and_csr("my-machine-id")
    assert "BEGIN PRIVATE KEY" in key_pem
    csr = x509.load_pem_x509_csr(csr_pem.encode("ascii"))
    assert csr.is_signature_valid
    cn = csr.subject.get_attributes_for_oid(x509.NameOID.COMMON_NAME)[0].value
    assert cn == "my-machine-id"


def test_needs_renewal():
    now = datetime(2026, 12, 1, 12, 0, tzinfo=timezone.utc)
    far = (now + timedelta(days=60)).strftime("%Y-%m-%dT%H:%M:%SZ")
    soon = (now + timedelta(days=10)).strftime("%Y-%m-%dT%H:%M:%SZ")
    assert needs_renewal("", 30, now) is False
    assert needs_renewal(far, 30, now) is False
    assert needs_renewal(soon, 30, now) is True


def test_enroll_and_renew_save_certs_atomically(tmp_path, monkeypatch):
    # Build a tiny self-signed cert in Python just to verify storage & renewal wiring
    from cryptography.hazmat.primitives import hashes, serialization
    from cryptography.hazmat.primitives.asymmetric import ec
    from cryptography.x509.oid import NameOID

    def fake_signed_cert(cn: str, days: int) -> str:
        k = ec.generate_private_key(ec.SECP256R1())
        now = datetime.now(timezone.utc)
        name = x509.Name([x509.NameAttribute(NameOID.COMMON_NAME, cn)])
        cert = (
            x509.CertificateBuilder()
            .subject_name(name).issuer_name(name).public_key(k.public_key())
            .serial_number(x509.random_serial_number())
            .not_valid_before(now - timedelta(minutes=1))
            .not_valid_after(now + timedelta(days=days))
            .sign(k, hashes.SHA256())
        )
        return cert.public_bytes(serialization.Encoding.PEM).decode("ascii")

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
                    "client_cert": fake_signed_cert("agent-uuid-1", days=5),  # soon to expire
                    "ca_cert": fake_signed_cert("CA", days=3650),
                })
            assert path == "/api/v1/cert/renew"
            return Reply(200, {
                "client_cert": fake_signed_cert("agent-uuid-1", days=90),
                "ca_cert": fake_signed_cert("CA", days=3650),
            })

        def set_tls(self, **kw):
            self.tls_updates.append(kw)

    ft = FakeTransport()
    monkeypatch.setattr("lanmon_agent.service.make_transport", lambda cfg, ident=None: ft)

    cfg = Config(server_url="https://monitor.lan", enrollment_token="enr_1", data_dir=tmp_path / "data")
    ident = enroll(cfg)
    assert "csr" in posted[0][1]
    assert (tmp_path / "data" / "certs" / "client.key").exists()
    assert (tmp_path / "data" / "certs" / "client.crt").exists()
    assert (tmp_path / "data" / "certs" / "ca.crt").exists()

    # 5 days < 30 days -> triggers renewal
    assert maybe_renew_cert(cfg, ident, ft) is True
    assert posted[1][0] == "/api/v1/cert/renew"
    assert len(ft.tls_updates) == 1
    reloaded = Identity.load(cfg.data_dir)
    assert reloaded is not None
    assert not needs_renewal(reloaded.cert_expires_at, 30)
