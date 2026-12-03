import unittest

from discover_agent import util
from discover_agent.sections import REGISTRY, SECTION_NAMES, ssh

# Throwaway keys generated for these tests.
RSA_PUB = "ssh-rsa AAAAB3NzaC1yc2EAAAADAQABAAABgQDUC5lJf3rZeffqI8VirBGC9zOxz0FZvMZYhP7wpX5lvAVhyz06izUrkhHx+KBrgiICIBMmZQfMEIZ8iuJwHm3Yyz++csqymtQmOgSpVWGTD8e7m/K4TJm4YfT3X5p9+Quys9mPc27xfWBNQQqgKHCKnlHuHjhkj3n6zT5+5mDV8B1t9ED1vRALFShGzcqLSRbb17ChxBiaMyNiB4WWrSYt3rWf2o8R/4ADLsYn+7nDWYzLgTD1euAWiHNFEn0LWR9Kjar8tWr8T1ciSqBDFQbU1XVPAoZ0lzzYJ197weB2jmAUuR6vT7sJpB50hYsxgGE2+FeMPTY8mRNvsmP+QBgE1Jixa7AODRWaNqB6GSz6R84L2X8cuiJ5Q20ZbRMngNZ9/zcSMEPOrC1J6CP82O0ZvvKe8qqvRw/HJTgWvtKf0GYarJrVnBzNtjqaeHUOpmxakKGdJrz1GTUPjHMmC3DadtzMgsVIwIWOI2oWINmflNDxuMsceRFr6eeqo62n48s= root@web01\n"
ED25519_PUB = "ssh-ed25519 AAAAC3NzaC1lZDI1NTE5AAAAIC82qvIGBUZfHyv2c2CPmacXLFyGMZ8JN+SiUvrtObtd root@web01\n"
ECDSA_PUB = "ecdsa-sha2-nistp384 AAAAE2VjZHNhLXNoYTItbmlzdHAzODQAAAAIbmlzdHAzODQAAABhBMDaqr0cmkLz3Wrdy4dX46+bUENXFbiNUbY65BWPEphVTOhC0kZzNviHwyY5vjuuW8xzQy0rhbS+aiUwFFGlRMhYtT0J1Sy8GVXDabJzxP8YVWxHkiIQycspOi6Y/UCKAQ== root@web01\n"

VERSION_96 = "OpenSSH_9.6p1 Ubuntu-3ubuntu13.5, OpenSSL 3.0.13 30 Jan 2024\n"
# OpenSSH before 9.6 has no -V: it complains and prints its version with the usage, exit 1.
VERSION_89 = (
    "sshd: illegal option -- V\n"
    "OpenSSH_8.9p1 Ubuntu-3ubuntu0.10, OpenSSL 3.0.2 15 Mar 2022\n"
    "usage: sshd [-46DdeiqTt] [-C connection_spec] [-c host_cert_file]\n"
)

SSHD_T = """port 22
addressfamily any
listenaddress [::]:22
listenaddress 0.0.0.0:22
permitrootlogin without-password
passwordauthentication no
pubkeyauthentication yes
usepam yes
banner none
authorizedkeysfile .ssh/authorized_keys .ssh/authorized_keys2
hostkey /etc/ssh/ssh_host_rsa_key
hostkey /etc/ssh/ssh_host_ecdsa_key
hostkey /etc/ssh/ssh_host_ed25519_key
ciphers chacha20-poly1305@openssh.com,aes256-gcm@openssh.com
macs umac-128-etm@openssh.com,hmac-sha2-256-etm@openssh.com
kexalgorithms sntrup761x25519-sha512@openssh.com,curve25519-sha256,ecdh-sha2-nistp256
hostkeyalgorithms ssh-ed25519,rsa-sha2-512,rsa-sha2-256
pubkeyacceptedalgorithms ssh-ed25519,rsa-sha2-512,rsa-sha2-256
"""

FILES = {
    "/usr/sbin/sshd": "",
    "/etc/ssh/ssh_host_rsa_key.pub": RSA_PUB,
    "/etc/ssh/ssh_host_ecdsa_key.pub": ECDSA_PUB,
    "/etc/ssh/ssh_host_ed25519_key.pub": ED25519_PUB,
}


def host(version=(0, VERSION_96, ""), config=(0, SSHD_T, ""), files=None, calls=None):
    files = FILES if files is None else files

    def run_full(cmd, **kw):
        if calls is not None:
            calls.append((cmd, kw))
        answer = version if cmd[1] == "-V" else config
        if isinstance(answer, Exception):
            raise answer
        code, out, err = answer
        return (code, err, out) if cmd[1] == "-V" else (code, out, err)

    return dict(run_full=run_full, reader=files.get, exists=lambda p: p in files)


class SshTest(unittest.TestCase):
    def test_registered_as_an_hourly_section(self):
        self.assertIs(REGISTRY["ssh"], ssh.collect)
        self.assertIn("ssh", SECTION_NAMES)

    def test_runs_sshd_from_its_system_path_in_a_clean_environment(self):
        calls = []
        ssh.collect(**host(calls=calls))
        self.assertEqual([c[0] for c in calls], [["/usr/sbin/sshd", "-V"], ["/usr/sbin/sshd", "-T"]])
        for _, kw in calls:
            self.assertEqual(kw["cwd"], "/")
            self.assertEqual(kw["env"], {"PATH": "/usr/sbin:/usr/bin:/sbin:/bin", "LC_ALL": "C"})

    def test_version_build_and_openssl(self):
        data = ssh.collect(**host()).data
        self.assertEqual(
            (data["version"], data["build"], data["openssl"]),
            ("9.6p1", "Ubuntu-3ubuntu13.5", "OpenSSL 3.0.13 30 Jan 2024"),
        )

    def test_version_of_an_sshd_without_dash_v(self):
        data = ssh.collect(**host(version=(1, VERSION_89, ""))).data
        self.assertEqual((data["version"], data["build"]), ("8.9p1", "Ubuntu-3ubuntu0.10"))

    def test_upstream_build_without_distribution_suffix(self):
        self.assertEqual(
            ssh.parse_version("OpenSSH_10.0p2, OpenSSL 3.5.0 8 Apr 2025\n"),
            {"version": "10.0p2", "build": None, "openssl": "OpenSSL 3.5.0 8 Apr 2025"},
        )

    def test_other_crypto_library_keeps_the_version(self):
        self.assertEqual(
            ssh.parse_version("OpenSSH_10.5p1, LibreSSL 3.3.6\n"),
            {"version": "10.5p1", "build": None, "openssl": "LibreSSL 3.3.6"},
        )

    def test_config_keeps_known_keys_and_splits_algorithm_lists(self):
        config = ssh.collect(**host()).data["config"]
        self.assertNotIn("banner", config)
        self.assertEqual(config["kexalgorithms"], [
            "sntrup761x25519-sha512@openssh.com", "curve25519-sha256", "ecdh-sha2-nistp256",
        ])
        self.assertEqual(config["listenaddress"], ["[::]:22", "0.0.0.0:22"])
        self.assertEqual(config["authorizedkeysfile"], [".ssh/authorized_keys .ssh/authorized_keys2"])
        self.assertEqual(config["permitrootlogin"], ["without-password"])

    def test_host_keys_with_type_size_and_fingerprint_never_the_comment(self):
        result = ssh.collect(**host())
        self.assertEqual(result.source_errors, {})
        self.assertEqual(result.data["host_keys"], [
            {"path": "/etc/ssh/ssh_host_ecdsa_key", "type": "ecdsa-sha2-nistp384", "bits": 384,
             "fingerprint": "SHA256:a+i0DvCPNBQlkJASVGOSQYoigrB1fdAe7wU+9WcP5qo"},
            {"path": "/etc/ssh/ssh_host_ed25519_key", "type": "ssh-ed25519", "bits": 256,
             "fingerprint": "SHA256:kG4rYF3pqEuJ83A0YTeSib5heRlIT4ULmGlwNqZVkZY"},
            {"path": "/etc/ssh/ssh_host_rsa_key", "type": "ssh-rsa", "bits": 3072,
             "fingerprint": "SHA256:ImaJgHXekozv6opaKQbhq5qIlYdAPIcLBE+/a+kekl8"},
        ])
        self.assertNotIn("root@web01", repr(result.data))

    def test_private_keys_are_never_read(self):
        read = []
        files = dict(FILES)
        kw = host(files=files)
        kw["reader"] = lambda p: read.append(p) or files.get(p)
        ssh.collect(**kw)
        self.assertTrue(read)
        self.assertTrue(all(p.endswith(".pub") for p in read))

    def test_missing_public_key_is_a_source_error_the_others_are_kept(self):
        files = {k: v for k, v in FILES.items() if "rsa" not in k}
        result = ssh.collect(**host(files=files))
        self.assertEqual([k["type"] for k in result.data["host_keys"]], ["ecdsa-sha2-nistp384", "ssh-ed25519"])
        self.assertEqual(
            result.source_errors["host_key:/etc/ssh/ssh_host_rsa_key"], "missing: /etc/ssh/ssh_host_rsa_key.pub"
        )

    def test_garbage_public_key_is_a_source_error(self):
        files = dict(FILES, **{"/etc/ssh/ssh_host_rsa_key.pub": "ssh-rsa AAAAC3NzaC1lZDI1NTE5AAAA root\n"})
        result = ssh.collect(**host(files=files))
        self.assertIn("no public key", result.source_errors["host_key:/etc/ssh/ssh_host_rsa_key"])

    def test_invalid_config_is_null_with_the_reason(self):
        result = ssh.collect(**host(config=(255, "", "/etc/ssh/sshd_config line 12: Bad configuration option: Foo")))
        self.assertIsNone(result.data["config"])
        self.assertIsNone(result.data["host_keys"])
        self.assertIn("Bad configuration option", result.source_errors["config"])
        self.assertEqual(result.data["version"], "9.6p1")

    def test_unreadable_version_is_null_with_the_reason(self):
        result = ssh.collect(**host(version=(1, "something else", "")))
        self.assertIsNone(result.data["version"])
        self.assertIn("no OpenSSH version", result.source_errors["version"])

    def test_without_sshd_the_section_is_not_installed(self):
        with self.assertRaises(util.NotInstalled):
            ssh.collect(**host(files={}))

    def test_rsa_size_from_the_modulus(self):
        key_type, bits, _ = ssh.parse_public_key(RSA_PUB)
        self.assertEqual((key_type, bits), ("ssh-rsa", 3072))


if __name__ == "__main__":
    unittest.main()
