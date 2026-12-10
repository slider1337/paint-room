"""Smoke-test the built web container from the Docker host."""
import base64
import hashlib
import os
import socket
import sys
import urllib.request

address = sys.argv[1]
host = os.environ.get("PAINT_HOST", "paint-room.de")
opener = urllib.request.build_opener(urllib.request.ProxyHandler({}))


def check(path, expected, *, origin=None):
    headers = {"Host": host}
    if origin:
        key = base64.b64encode(os.urandom(16)).decode()
        headers.update({"Origin": origin, "Connection": "Upgrade", "Upgrade": "websocket",
                        "Sec-WebSocket-Version": "13", "Sec-WebSocket-Key": key})
        with socket.create_connection((address, 80), timeout=5) as conn:
            request = f"GET {path} HTTP/1.1\r\n" + "".join(f"{k}: {v}\r\n" for k, v in headers.items())
            conn.sendall((request + "\r\n").encode())
            stream = conn.makefile("rb")
            status = int(stream.readline().split()[1])
            if status == expected == 101:
                accept = hashlib.sha1((key + "258EAFA5-E914-47DA-95CA-C5AB0DC85B11").encode()).digest()
                import http.client
                assert http.client.parse_headers(stream)["Sec-WebSocket-Accept"] == base64.b64encode(accept).decode()
    else:
        try:
            with opener.open(urllib.request.Request("http://" + address + path, headers=headers), timeout=5) as response:
                status = response.status
                if status == expected == 200:
                    assert b"Paint Room" in response.read()
        except urllib.error.HTTPError as error:
            status = error.code
    if status != expected:
        raise RuntimeError(f"{path}: expected {expected}, received {status}")


check("/", 200)
check("/composer.json", 404)
check("/wss2/paintroom", 403, origin="https://example.org")
for route in ["/paintroom", "/wss2/paintroom", "/rooms/main/socket"]:
    check(route, 401, origin="https://" + host)
print("Static site and WebSocket proxy OK")

with opener.open("http://" + address + "/auth/session", timeout=5) as response:
    assert response.read() == b"null"
