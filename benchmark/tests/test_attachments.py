import struct
import zlib

import pytest
import requests

from conftest import BASE


def chunk(kind, data):
    return struct.pack(">I", len(data)) + kind + data + struct.pack(">I", zlib.crc32(kind + data))


PNG = (b"\x89PNG\r\n\x1a\n" + chunk(b"IHDR", struct.pack(">IIBBBBB", 1, 1, 8, 2, 0, 0, 0))
       + chunk(b"IDAT", zlib.compress(b"\x00\xff\x00\x00")) + chunk(b"IEND", b""))


def upload(post_url, user, name, content):
    headers = {"Accept": "application/json"}
    if user:
        headers["Authorization"] = f"Bearer {user['token']}"
    return requests.post(BASE + post_url, headers=headers, files={"file": (name, content)}, timeout=30)


@pytest.fixture
def scene(make_user, make_post):
    user = make_user()
    post = make_post(user)
    url = f"/api/posts/{post['id']}/attachments"
    response = upload(url, user, "dot.png", PNG)
    assert response.status_code == 201, response.text[:200]
    return user, post, url, response.json()


def test_upload_returns_attachment(scene):
    _, _, _, item = scene
    assert item == {"id": item["id"], "name": "dot.png", "size": len(PNG), "mime_type": "image/png"}


def test_list_and_download(api, scene):
    _, _, url, item = scene
    assert api("GET", url).json()["data"] == [item]
    response = api("GET", f"/api/attachments/{item['id']}")
    assert response.content == PNG
    assert response.headers["Content-Type"].startswith("image/png")
    assert "attachment" in response.headers["Content-Disposition"]


@pytest.mark.parametrize("name, content", [
    ("fake.png", b"<?php echo 1; ?>"),
    ("big.png", PNG + b"0" * 1_200_000),
])
def test_rejects_bad_file(scene, name, content):
    user, _, url, _ = scene
    assert upload(url, user, name, content).status_code == 422


def test_missing_file(api, scene):
    user, _, url, _ = scene
    assert api("POST", url, user["token"]).status_code == 422


def test_permissions(api, scene, make_user):
    _, _, url, item = scene
    stranger, path = make_user(), f"/api/attachments/{item['id']}"
    assert upload(url, None, "a.png", PNG).status_code == 401
    assert upload(url, stranger, "a.png", PNG).status_code == 403
    assert api("DELETE", path).status_code == 401
    assert api("DELETE", path, stranger["token"]).status_code == 403


def test_author_deletes(api, scene):
    user, _, _, item = scene
    path = f"/api/attachments/{item['id']}"
    assert api("DELETE", path, user["token"]).status_code == 204
    assert api("GET", path).status_code == 404


def test_deleting_post_deletes_attachments(api, scene):
    user, post, _, item = scene
    api("DELETE", f"/api/posts/{post['id']}", user["token"])
    assert api("GET", f"/api/attachments/{item['id']}").status_code == 404
