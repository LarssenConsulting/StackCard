import json
import unittest

from discover_agent import util
from discover_agent.sections import apache as section

CTL_M = """\
Loaded Modules:
 core_module (static)
 so_module (static)
 rewrite_module (shared)
 php_module (shared)
 alias_module (shared)
"""

CTL_S = """\
VirtualHost configuration:
*:80                   is a NameVirtualHost
         default server a.example (/etc/apache2/sites-enabled/a.conf:1)
         port 80 namevhost a.example (/etc/apache2/sites-enabled/a.conf:1)
*:443                  b.example (/etc/apache2/sites-enabled/b.conf:2)
"""

A_CONF = """\
<VirtualHost *:80>
    ServerName a.example
    ServerAdmin root@a.example
</VirtualHost>
"""

B_CONF = """\
# comment
<VirtualHost *:443>
    ServerName b.example
    SSLCertificateKeyFile /etc/ssl/private/b.key
</VirtualHost>
<VirtualHost *:443>
    ServerName b.example
    SSLCertificateKeyFile /etc/ssl/private/b.key
</VirtualHost>
"""

APACHE2_CONF = """\
ServerAdmin root@x
protocols h2 http/1.1
# Protocols h2c
<Directory /var/www/>
\tallowoverride  All
</Directory>
LimitRequestFieldSize 16000
"""

X_CONF = """\
<VirtualHost *:80>
    VirtualDocumentRoot /var/www/%0/public
</VirtualHost>
"""


DUMP_CMD = "apache2ctl -t -D DUMP_INCLUDES"


def dump_includes(files):
    """What `apache2ctl -t -D DUMP_INCLUDES` prints for these files, apache2.conf first."""
    paths = sorted(files, key=lambda p: (not p.endswith("/apache2.conf"), p))
    lines = ["Included configuration files:"]
    for index, path in enumerate(paths):
        lines.append(f"  (*) {path}" if index == 0 else f"    ({index * 10}) {path}")
    return "\n".join(lines) + "\n"


def make(files=None, outputs=None, walk=None, links=None, targets=None, walk_errors=()):
    files = {} if files is None else files
    outputs = {"apache2ctl -M": CTL_M, "apache2ctl -S": CTL_S, DUMP_CMD: dump_includes(files)} if outputs is None else outputs

    def runner(cmd, **kw):
        out = outputs.get(" ".join(cmd))
        if out is None:
            raise util.CommandError(f"command not found: {cmd[0]}")
        if isinstance(out, Exception):
            raise out
        return out

    walk = sorted(files) if walk is None else walk

    def walker(root, onerror=None):
        for exc in walk_errors:
            onerror(exc)
        return [p for p in walk if p.startswith(root + "/")]

    return section.collect(
        runner=runner,
        reader=files.get,
        walker=walker,
        read_target=(targets or {}).get,
        islink=lambda p: p in (links or {}),
        resolve=lambda p: (links or {}).get(p, p),
    )


FILES = {
    "/etc/apache2/apache2.conf": APACHE2_CONF,
    "/etc/apache2/sites-available/a.conf": A_CONF,
    "/etc/apache2/sites-available/b.conf": B_CONF,
    "/etc/apache2/sites-available/x.conf": X_CONF,
}


class ModulesTest(unittest.TestCase):
    def test_modules_from_ctl_m(self):
        data = make(FILES).data
        self.assertEqual(data["modules"], ["alias_module", "core_module", "php_module", "rewrite_module", "so_module"])


class VhostsTest(unittest.TestCase):
    def test_vhosts_from_ctl_s(self):
        files = {"/etc/apache2/sites-enabled/a.conf": A_CONF, "/etc/apache2/sites-enabled/b.conf": B_CONF}
        files.update(FILES)
        data = make(files).data
        self.assertEqual(
            [(v["server_name"], v["port"], v["file"], v["line"]) for v in data["vhosts"]],
            [("a.example", 80, "/etc/apache2/sites-enabled/a.conf", 1),
             ("b.example", 443, "/etc/apache2/sites-enabled/b.conf", 2)],
        )


class DirectivesTest(unittest.TestCase):
    def test_extract_directives(self):
        data = make(FILES).data
        found = [(d["file"], d["line"], d["directive"], d["value"]) for d in data["directives"]]
        self.assertIn(("/etc/apache2/apache2.conf", 2, "Protocols", "h2 http/1.1"), found)
        self.assertIn(("/etc/apache2/apache2.conf", 5, "AllowOverride", "All"), found)
        self.assertIn(("/etc/apache2/apache2.conf", 7, "LimitRequestFieldSize", "16000"), found)
        self.assertIn(("/etc/apache2/sites-available/x.conf", 2, "VirtualDocumentRoot", "/var/www/%0/public"), found)
        self.assertEqual(len(found), 4)  # the commented Protocols line is ignored
        dumped = json.dumps(data["directives"])
        self.assertNotIn("ServerAdmin", dumped)
        self.assertNotIn("SSLCertificateKeyFile", dumped)
        self.assertNotIn("b.key", dumped)

    def test_enabled_flag(self):
        links = {"/etc/apache2/sites-enabled/x.conf": "/etc/apache2/sites-available/x.conf"}
        files = dict(FILES)
        files["/etc/apache2/sites-available/y.conf"] = "Protocols h2\n"
        files["/etc/apache2/sites-enabled/x.conf"] = X_CONF  # what the link shows
        data = make(files, links=links).data
        by_file = {d["file"]: d["enabled"] for d in data["directives"]}
        self.assertTrue(by_file["/etc/apache2/apache2.conf"])
        self.assertTrue(by_file["/etc/apache2/sites-available/x.conf"])
        self.assertFalse(by_file["/etc/apache2/sites-available/y.conf"])
        self.assertNotIn("/etc/apache2/sites-enabled/x.conf", by_file)  # not counted twice

    def test_unreadable_file_is_a_source_error(self):
        files = dict(FILES)
        walk = sorted(files) + ["/etc/apache2/conf-available/secret.conf"]
        result = make(files, walk=walk)
        self.assertIn("/etc/apache2/conf-available/secret.conf", " ".join(result.source_errors))
        self.assertEqual(len(result.data["directives"]), 4)

    def test_value_is_redacted(self):
        files = {"/etc/apache2/apache2.conf": "Protocols https://u:pw@h.example/x\n"}
        value = make(files).data["directives"][0]["value"]
        self.assertNotIn("pw@", value)


class LinkTest(unittest.TestCase):
    LINK = "/etc/apache2/sites-enabled/x.conf"

    def test_link_outside_root_is_read_directly(self):
        files = {self.LINK: "unused"}
        result = make(files, links={self.LINK: "/srv/app/x.conf"}, targets={"/srv/app/x.conf": "Protocols h2\n"},
                      outputs={"apache2ctl -M": CTL_M, "apache2ctl -S": "", DUMP_CMD: dump_includes(files)})
        self.assertEqual(
            [(d["file"], d["line"], d["enabled"]) for d in result.data["directives"]],
            [("/srv/app/x.conf", 1, True)],
        )
        self.assertEqual(result.source_errors, {})

    def test_dangling_link_is_a_source_error(self):
        result = make({self.LINK: "unused"}, links={self.LINK: "/srv/gone.conf"}, targets={})
        self.assertEqual(result.data["directives"], [])
        self.assertIn("read /srv/gone.conf", result.source_errors)

    def test_relative_link_resolved_to_available(self):
        # realpath already turned ../sites-available/x.conf into an absolute path
        files = {self.LINK: "unused", "/etc/apache2/sites-available/x.conf": X_CONF}
        result = make(files, links={self.LINK: "/etc/apache2/sites-available/x.conf"})
        self.assertEqual([(d["file"], d["enabled"]) for d in result.data["directives"]],
                         [("/etc/apache2/sites-available/x.conf", True)])

    def test_walk_error_is_a_source_error(self):
        result = make(FILES, walk_errors=[PermissionError(13, "denied", "/etc/apache2/private")])
        self.assertIn("walk /etc/apache2/private", result.source_errors)


class ParsingTest(unittest.TestCase):
    def test_backslash_continued_directive(self):
        files = {"/etc/apache2/apache2.conf": "Protocols \\\n  h2 \\\n  http/1.1\nAllowOverride None\n"}
        found = [(d["line"], d["directive"], d["value"]) for d in make(files).data["directives"]]
        self.assertEqual(found, [(1, "Protocols", "h2  http/1.1"), (4, "AllowOverride", "None")])

    def test_ipv6_virtualhost_port(self):
        conf = "<VirtualHost [2001:db8::1]:8080>\n  ServerName v6.example\n</VirtualHost>\n"
        ctl_s = "[2001:db8::1]:8080 v6.example (/etc/apache2/sites-enabled/v6.conf:1)\n"
        files = {"/etc/apache2/sites-enabled/v6.conf": conf}
        vhosts = make(files, outputs={"apache2ctl -M": CTL_M, "apache2ctl -S": ctl_s}).data["vhosts"]
        self.assertEqual([(v["server_name"], v["port"]) for v in vhosts], [("v6.example", 8080)])

    def test_vhost_without_block_falls_back_to_ctl_s(self):
        ctl_s = "         port 80 namevhost ghost.example (/etc/apache2/sites-enabled/g.conf:7)\n"
        files = {"/etc/apache2/sites-enabled/g.conf": "# generated\n"}
        vhosts = make(files, outputs={"apache2ctl -M": CTL_M, "apache2ctl -S": ctl_s}).data["vhosts"]
        self.assertEqual(vhosts, [{"server_name": "ghost.example", "port": 80,
                                   "file": "/etc/apache2/sites-enabled/g.conf", "line": 7}])

    def test_vhosts_sorted(self):
        ctl_s = ("*:443 z.example (/etc/apache2/sites-enabled/z.conf:1)\n"
                 "*:80 a.example (/etc/apache2/sites-enabled/a.conf:1)\n")
        files = {"/etc/apache2/sites-enabled/z.conf": "<VirtualHost *:443>\nServerName z.example\n</VirtualHost>\n",
                 "/etc/apache2/sites-enabled/a.conf": "<VirtualHost *:80>\nServerName a.example\n</VirtualHost>\n"}
        vhosts = make(files, outputs={"apache2ctl -M": CTL_M, "apache2ctl -S": ctl_s}).data["vhosts"]
        self.assertEqual([v["server_name"] for v in vhosts], ["a.example", "z.example"])


class FailureTest(unittest.TestCase):
    def test_no_apache_is_not_installed(self):
        with self.assertRaises(util.NotInstalled):
            make(FILES, outputs={})

    def test_ctl_s_failure_is_null_with_source_error(self):
        result = make(FILES, outputs={"apache2ctl -M": CTL_M, "apache2ctl -S": util.CommandError("boom")})
        self.assertIsNone(result.data["vhosts"])
        self.assertIn("apache2ctl -S", result.source_errors)
        self.assertIsNotNone(result.data["modules"])

    def test_ctl_m_failure_is_null_with_source_error(self):
        result = make(FILES, outputs={"apache2ctl -M": util.CommandError("boom"), "apache2ctl -S": CTL_S})
        self.assertIsNone(result.data["modules"])
        self.assertIn("apache2ctl -M", result.source_errors)
        self.assertIsNotNone(result.data["vhosts"])


if __name__ == "__main__":
    unittest.main()


VHOST = """\
<VirtualHost *:443>
\tServerName shop.example
\tDocumentRoot /var/www/shop/public
\tSSLEngine on
\tSSLCertificateFile /etc/ssl/certs/shop.crt
\tSSLCertificateKeyFile /etc/ssl/private/shop.key
\tProtocols h2 http/1.1
\t<Directory /var/www/shop>
\t\tOptions -Indexes +FollowSymLinks
\t\tAllowOverride None
\t\tRequire all granted
\t</Directory>
\t<FilesMatch \\.php$>
\t\tSetHandler "proxy:unix:/run/php/php8.3-fpm.sock|fcgi://localhost"
\t</FilesMatch>
\tHeader always set Strict-Transport-Security "max-age=63072000"
\tRewriteEngine On
\tRewriteRule ^/old/(.*)$ /new/$1 [R=301,L]
\tProxyPass /api http://127.0.0.1:3000/api
\tErrorLog ${APACHE_LOG_DIR}/shop-error.log
\tCustomLog ${APACHE_LOG_DIR}/shop-access.log combined
</VirtualHost>
"""


class ConfigFilesTest(unittest.TestCase):
    def test_parse_dump_includes_in_load_order(self):
        out = """Included configuration files:
  (*) /etc/apache2/apache2.conf
    (146) /etc/apache2/mods-enabled/ssl.load
    (147) /etc/apache2/mods-enabled/ssl.conf
      (12) /etc/letsencrypt/options-ssl-apache.conf
    (225) /etc/apache2/sites-enabled/shop.conf
"""
        self.assertEqual(section.parse_dump_includes(out), [
            "/etc/apache2/apache2.conf", "/etc/apache2/mods-enabled/ssl.load", "/etc/apache2/mods-enabled/ssl.conf",
            "/etc/letsencrypt/options-ssl-apache.conf", "/etc/apache2/sites-enabled/shop.conf",
        ])

    def test_files_in_load_order_with_their_content_and_no_load_file(self):
        files = {"/etc/apache2/apache2.conf": APACHE2_CONF, "/etc/apache2/mods-enabled/ssl.load": "LoadModule ssl_module x\n",
                 "/etc/apache2/sites-enabled/shop.conf": VHOST}
        data = make(files).data["files"]
        self.assertEqual([f["path"] for f in data], ["/etc/apache2/apache2.conf", "/etc/apache2/sites-enabled/shop.conf"])
        self.assertEqual([f["order"] for f in data], [0, 1])
        self.assertEqual(data[1]["content"], VHOST)  # an ordinary vhost leaves unchanged
        self.assertEqual(data[1]["size"], len(VHOST.encode()))
        self.assertFalse(data[1]["too_large"])

    def test_secrets_are_masked(self):
        conf = """<VirtualHost *:80>
\tSetEnv DB_PASSWORD hunter2
\tSetEnv APP_ENV production
\tSetEnvIf Host example API_TOKEN=abc123
\tRequestHeader set Authorization "Basic dXNlcjpwYXNz"
\tRequestHeader set X-Api-Key 0123456789abcdef
\tHeader set X-Frame-Options SAMEORIGIN
\tAuthLDAPBindPassword "s3cr3t"
\tDBDParams "host=db user=app pass=dbpass"
\tProxyPass /x http://admin:pw@10.0.0.5/
</VirtualHost>
"""
        content = make({"/etc/apache2/apache2.conf": APACHE2_CONF, "/etc/apache2/sites-enabled/s.conf": conf}).data["files"][1]["content"]
        for secret in ("hunter2", "abc123", "dXNlcjpwYXNz", "0123456789abcdef", "s3cr3t", "dbpass", "admin:pw"):
            self.assertNotIn(secret, content)
        for kept in ("SetEnv APP_ENV production", "X-Frame-Options SAMEORIGIN", "SetEnv DB_PASSWORD ***"):
            self.assertIn(kept, content)

    def test_large_file_keeps_its_path_without_content(self):
        big = "# x\n" * (section.FILE_LIMIT // 4 + 10)
        data = make({"/etc/apache2/apache2.conf": APACHE2_CONF, "/etc/apache2/sites-enabled/big.conf": big}).data["files"]
        self.assertEqual(data[1]["content"], None)
        self.assertTrue(data[1]["too_large"])
        self.assertEqual(data[1]["size"], len(big.encode()))

    def test_total_limit(self):
        chunk = "# y\n" * (section.FILE_LIMIT // 4 - 10)
        files = {"/etc/apache2/apache2.conf": APACHE2_CONF}
        files.update({f"/etc/apache2/sites-enabled/s{i:02}.conf": chunk for i in range(12)})
        data = make(files).data["files"]
        sent = sum(len(f["content"].encode()) for f in data if f["content"] is not None)
        self.assertLessEqual(sent, section.TOTAL_LIMIT)
        self.assertTrue(data[-1]["too_large"])

    def test_unreadable_file_is_kept_without_content(self):
        files = {"/etc/apache2/apache2.conf": APACHE2_CONF}
        result = make(files, outputs={"apache2ctl -M": CTL_M, "apache2ctl -S": CTL_S,
                                      DUMP_CMD: dump_includes({**files, "/etc/apache2/sites-enabled/gone.conf": ""})})
        gone = result.data["files"][1]
        self.assertEqual((gone["path"], gone["content"], gone["size"]), ("/etc/apache2/sites-enabled/gone.conf", None, None))
        self.assertIn("read /etc/apache2/sites-enabled/gone.conf", result.source_errors)

    def test_dump_failure_is_null_with_source_error(self):
        result = make(FILES, outputs={"apache2ctl -M": CTL_M, "apache2ctl -S": CTL_S,
                                      DUMP_CMD: util.CommandError("AH00526: Syntax error")})
        self.assertIsNone(result.data["files"])
        self.assertIn(DUMP_CMD, result.source_errors)
        self.assertIsNotNone(result.data["vhosts"])


class RedactConfigTest(unittest.TestCase):
    def test_continued_lines_defines_quoted_values_rewrite_env_and_secret_directives(self):
        conf = (
            "SetEnv DB_PASSWORD \\\n    hunter2\n"
            "Define API_SECRET topsecret\n"
            "Define SITE_NAME shop\n"
            "SetEnvIf Host example API_TOKEN=\"quoted value\" MODE=prod\n"
            "RewriteRule ^/x$ - [E=APP_KEY:rewritekey,E=LANG:fr]\n"
            "OIDCClientSecret oidcsecret\n"
            "OIDCCryptoPassphrase oidcpass\n"
            "AuthDBDUserPassword dbdpass\n"
            "SSLPassPhraseDialog exec:/usr/share/apache2/ask-for-passphrase\n"
        )
        masked = section.redact_config(conf)
        for secret in ("hunter2", "topsecret", "quoted value", "rewritekey", "oidcsecret", "oidcpass", "dbdpass"):
            self.assertNotIn(secret, masked)
        for kept in ("Define SITE_NAME shop", "MODE=prod", "SSLPassPhraseDialog exec:/usr/share/apache2/ask-for-passphrase"):
            self.assertIn(kept, masked)
        # The general `redact` masks the rest of a word after a secret name: over-masking, marked by ***, is the rule.
        self.assertIn("[E=APP_KEY:***", masked)

    def test_same_secret_names_as_redact_and_quoted_names(self):
        conf = (
            "SetEnv DB_PWD pwdvalue\n"
            "Define SMTP_AUTH authvalue\n"
            "SetEnv \"API_KEY\" quotedkey\n"
            "RequestHeader set \"Authorization\" \"Basic quotedheader\"\n"
            "SetEnv AUTHOR_NAME Alice\n"
        )
        masked = section.redact_config(conf)
        for secret in ("pwdvalue", "authvalue", "quotedkey", "quotedheader"):
            self.assertNotIn(secret, masked)
        self.assertIn("SetEnv AUTHOR_NAME Alice", masked)  # AUTH only marks a secret as a whole word, as in redact

    def test_header_names_with_a_trailing_colon(self):
        conf = (
            "RequestHeader set Authorization: \"Basic colonheader\"\n"
            "RequestHeader set \"Authorization:\" \"Basic quotedcolon\"\n"
            "Header set Set-Cookie: \"sid=cookievalue\"\n"
            "Header set X-Frame-Options: SAMEORIGIN\n"
        )
        masked = section.redact_config(conf)
        for secret in ("colonheader", "quotedcolon", "cookievalue"):
            self.assertNotIn(secret, masked)
        self.assertIn("X-Frame-Options: SAMEORIGIN", masked)
