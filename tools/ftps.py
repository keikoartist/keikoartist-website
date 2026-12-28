"""Encrypted FTP (FTPS) to the hosting with a fully checked certificate (security audit LAIN-04, 28 Dec 2026).

The hosting's FTP certificate is made for the server's own name (TLS_NAME below, read on 28 Dec 2026 with
ftp-cert-check.yml), not for the name in the FTP_SERVER secret. So we connect to FTP_SERVER and check the
certificate against TLS_NAME: trusted issuer, name and dates are all checked, on the control connection and on
every data connection, before the login is sent. A wrong certificate stops the connection. There is no fallback
to plain FTP or to an unchecked certificate.
If the hosting moves the account to another server, run ftp-cert-check.yml and set the FTP_TLS_NAME secret
(or change TLS_NAME here) to the name it shows.
"""
import ftplib
import os
import ssl

TLS_NAME = (os.environ.get('FTP_TLS_NAME') or '').strip() or 'galaggara.iixcp.rumahweb.net'


def connect(host, user, pwd, port=21, timeout=90):
    f = ftplib.FTP_TLS(context=ssl.create_default_context(), timeout=timeout)
    f.connect(host, port)
    f.host = TLS_NAME   # the name the certificate is checked against (AUTH TLS and data connections); PASV still uses the server's IP
    f.login(user, pwd)  # AUTH TLS and the certificate check happen here, before the user name and password are sent
    f.prot_p()          # data connections encrypted and checked too
    f.set_pasv(True)
    return f
