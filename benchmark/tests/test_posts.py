import pytest

VALID = {"title": "New", "body": "Text"}


@pytest.fixture
def author(make_user):
    return make_user()


@pytest.fixture
def post(make_post, author):
    return make_post(author)


def test_create_returns_post(author, post):
    assert set(post) == {"id", "title", "body", "author", "created_at"}
    assert post["author"] == {"id": author["user"]["id"], "name": author["name"]}


def test_author_cannot_be_spoofed(api, author, make_user):
    other = make_user()["user"]["id"]
    response = api("POST", "/api/posts", author["token"], **VALID, author_id=other, user_id=other)
    assert response.json()["author"]["id"] == author["user"]["id"]


def test_anyone_can_read(api, post):
    assert api("GET", f"/api/posts/{post['id']}").json() == post
    assert post in api("GET", "/api/posts").json()["data"]


def test_list_is_newest_first(api, author, make_post):
    ids = [make_post(author)["id"], make_post(author)["id"]]
    listed = [p["id"] for p in api("GET", "/api/posts").json()["data"] if p["id"] in ids]
    assert listed == ids[::-1]


@pytest.mark.parametrize("field, value", [
    ("title", ""), ("title", "a" * 151), ("body", ""), ("body", "a" * 5001),
])
def test_invalid_input(api, author, field, value):
    response = api("POST", "/api/posts", author["token"], **{**VALID, field: value})
    assert response.status_code == 422
    assert field in response.json()["errors"]


def test_create_requires_login(api):
    assert api("POST", "/api/posts", **VALID).status_code == 401


def test_author_updates_post(api, author, post):
    response = api("PUT", f"/api/posts/{post['id']}", author["token"], **VALID)
    assert response.status_code == 200
    assert api("GET", f"/api/posts/{post['id']}").json()["title"] == "New"


@pytest.mark.parametrize("method", ["PUT", "DELETE"])
def test_other_user_is_forbidden(api, make_user, post, method):
    response = api(method, f"/api/posts/{post['id']}", make_user()["token"], **VALID)
    assert response.status_code == 403
    assert api("GET", f"/api/posts/{post['id']}").json() == post


@pytest.mark.parametrize("method", ["PUT", "DELETE"])
def test_change_requires_login(api, post, method):
    assert api(method, f"/api/posts/{post['id']}", **VALID).status_code == 401


def test_author_deletes_post(api, author, post):
    assert api("DELETE", f"/api/posts/{post['id']}", author["token"]).status_code == 204
    assert api("GET", f"/api/posts/{post['id']}").status_code == 404
