import pytest


@pytest.fixture
def admin(api):
    return api("POST", "/api/login", email="admin@example.lv", password="admin-password").json()


@pytest.fixture
def scene(api, make_user, make_post):
    owner, first, second = make_user(), make_user(), make_user()
    post = make_post(owner)
    return owner, first, second, post


def comment(api, user, post):
    response = api("POST", f"/api/posts/{post['id']}/comments", user["token"], text="x")
    assert response.status_code == 201, response.text[:200]
    return response.json()["id"]


def inbox(api, user):
    response = api("GET", "/api/notifications", user["token"])
    assert response.status_code == 200, response.text[:200]
    return response.json()


def brief(api, user):
    return [(n["type"], n["comment_id"], n["actor"]["id"]) for n in inbox(api, user)["data"]]


def test_comment_notifies_author_only(api, scene):
    owner, first, _, post = scene
    made = comment(api, first, post)
    assert brief(api, owner) == [("comment", made, first["user"]["id"])]
    assert brief(api, first) == []
    note = inbox(api, owner)["data"][0]
    assert set(note) == {"id", "type", "post_id", "comment_id", "actor", "read", "created_at"}
    assert (note["post_id"], note["read"]) == (post["id"], False)


def test_reply_and_no_duplicates(api, scene):
    owner, first, second, post = scene
    comment(api, first, post)
    comment(api, owner, post)
    comment(api, first, post)
    last = comment(api, second, post)
    assert [n[0] for n in brief(api, first)] == ["reply", "reply"]
    assert brief(api, first)[0] == ("reply", last, second["user"]["id"])
    assert [n[0] for n in brief(api, owner)] == ["comment", "comment", "comment"]


def test_deleting_comment_removes_notification(api, scene):
    owner, first, _, post = scene
    made = comment(api, first, post)
    assert api("DELETE", f"/api/comments/{made}", first["token"]).status_code == 204
    assert brief(api, owner) == []


def test_staff_delete_of_comment(api, scene, admin):
    owner, first, _, post = scene
    made = comment(api, first, post)
    api("DELETE", f"/api/comments/{made}", admin["token"])
    assert brief(api, first) == [("moderation", made, admin["user"]["id"])]
    assert brief(api, owner) == []


def test_staff_delete_of_post(api, scene, admin):
    owner, first, second, post = scene
    comment(api, first, post)
    comment(api, second, post)
    api("DELETE", f"/api/posts/{post['id']}", admin["token"])
    assert brief(api, owner) == [("moderation", None, admin["user"]["id"])]
    assert inbox(api, owner)["data"][0]["post_id"] == post["id"]
    assert brief(api, first) == []


def test_staff_under_own_post_is_not_moderation(api, make_user, make_post, admin):
    post = make_post(admin, title="Admin post")
    user = make_user()
    made = comment(api, user, post)
    assert api("DELETE", f"/api/comments/{made}", admin["token"]).status_code == 204
    assert brief(api, user) == []


def test_read_and_unread(api, scene):
    owner, first, _, post = scene
    comment(api, first, post)
    comment(api, first, post)
    note = inbox(api, owner)["data"][0]["id"]
    path = f"/api/notifications/{note}/read"
    assert api("POST", path, first["token"]).status_code == 404
    assert api("POST", path, owner["token"]).status_code == 204
    assert api("POST", path, owner["token"]).status_code == 204
    assert inbox(api, owner)["meta"]["unread"] == 1
    assert api("POST", "/api/notifications/read-all", owner["token"]).status_code == 204
    assert inbox(api, owner)["meta"]["unread"] == 0
    assert all(n["read"] for n in inbox(api, owner)["data"])


@pytest.mark.parametrize("method, path", [
    ("GET", "/api/notifications"), ("POST", "/api/notifications/1/read"), ("POST", "/api/notifications/read-all"),
])
def test_requires_login(api, method, path):
    assert api(method, path).status_code == 401
