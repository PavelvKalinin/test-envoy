import socket
import ssl
import time


SOCKET_PATH = "/socket/envoy_proxy.sock"


def wait_for_socket(path: str, timeout_sec: int = 20) -> None:
    deadline = time.time() + timeout_sec
    while time.time() < deadline:
        try:
            sock = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
            sock.connect(path)
            sock.close()
            return
        except OSError:
            time.sleep(0.5)
    raise TimeoutError(f"Unix socket not ready: {path}")


def read_http_response(sock_obj) -> tuple[int, str]:
    data = b""
    while b"\r\n\r\n" not in data:
        chunk = sock_obj.recv(4096)
        if not chunk:
            break
        data += chunk

    header = data.split(b"\r\n\r\n", 1)[0].decode("iso-8859-1", errors="replace")
    status_line = header.split("\r\n", 1)[0]
    parts = status_line.split(" ", 2)
    if len(parts) < 2 or not parts[1].isdigit():
        raise RuntimeError(f"Bad HTTP status line: {status_line}")
    return int(parts[1]), header


def test_http_via_proxy_uds() -> None:
    sock = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
    sock.connect(SOCKET_PATH)
    req = (
        "GET http://example.com/ HTTP/1.1\r\n"
        "Host: example.com\r\n"
        "Connection: close\r\n\r\n"
    ).encode("ascii")
    sock.sendall(req)
    status, headers = read_http_response(sock)
    sock.close()
    if status < 200 or status >= 400:
        raise AssertionError(f"HTTP via proxy failed, status={status}\n{headers}")
    print(f"[OK] HTTP endpoint via proxy socket, status={status}")


def test_https_via_connect_proxy_uds() -> None:
    raw = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
    raw.connect(SOCKET_PATH)

    connect_req = (
        "CONNECT example.com:443 HTTP/1.1\r\n"
        "Host: example.com:443\r\n"
        "Connection: keep-alive\r\n\r\n"
    ).encode("ascii")
    raw.sendall(connect_req)
    status, headers = read_http_response(raw)
    if status != 200:
        raw.close()
        raise AssertionError(f"CONNECT failed, status={status}\n{headers}")

    tls = ssl.create_default_context().wrap_socket(raw, server_hostname="example.com")
    tls_req = (
        "GET / HTTP/1.1\r\n"
        "Host: example.com\r\n"
        "Connection: close\r\n\r\n"
    ).encode("ascii")
    tls.sendall(tls_req)
    tls_status, tls_headers = read_http_response(tls)
    tls.close()

    if tls_status < 200 or tls_status >= 400:
        raise AssertionError(
            f"HTTPS via CONNECT proxy failed, status={tls_status}\n{tls_headers}"
        )
    print(f"[OK] HTTPS endpoint via CONNECT over proxy socket, status={tls_status}")


if __name__ == "__main__":
    wait_for_socket(SOCKET_PATH, timeout_sec=30)
    test_http_via_proxy_uds()
    test_https_via_connect_proxy_uds()
    print("[OK] All proxy tests passed")
