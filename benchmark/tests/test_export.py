import csv
import io
import uuid

import pytest

HEADER = ["id", "title", "author", "created_at", "comments_count", "tags"]


@pytest.fixture
def admin(api):
    return api("POST", "/api/login", email="admin@example.lv", password="admin-password").json()


def export(api, user, query=""):
    response = api("GET", f"/api/posts/export?{query}", user["token"])
    assert response.status_code == 200, response.text[:200]
    return list(csv.reader(io.StringIO(response.content.decode("utf-8"), newline="")))


def test_headers_and_own_posts_only(api, make_user, make_post):
    user = make_user()
    ids = [str(make_post(user)["id"]), str(make_post(user)["id"])]
    make_post(make_user())
    response = api("GET", "/api/posts/export", user["token"])
    assert response.headers["Content-Type"].lower().replace(" ", "") == "text/csv;charset=utf-8"
    assert response.headers["Content-Disposition"].startswith("attachment")
    assert "posts.csv" in response.headers["Content-Disposition"]
    rows = export(api, user)
    assert rows[0] == HEADER
    assert [r[0] for r in rows[1:]] == ids[::-1]


def test_columns(api, make_user, make_post):
    user = make_user()
    post = make_post(user, title='Ā, "quoted"')
    for _ in range(2):
        api("POST", f"/api/posts/{post['id']}/comments", user["token"], text="x")
    api("PUT", f"/api/posts/{post['id']}/tags", user["token"], tags=["b", "a"])
    row = export(api, user)[1]
    assert row[1:3] + row[4:] == ['Ā, "quoted"', "Anna", "2", "a;b"]


@pytest.mark.parametrize("title", ["=1+1", "+1", "-1", "@x"])
def test_formula_is_escaped(api, make_user, make_post, title):
    user = make_user()
    make_post(user, title=title)
    assert export(api, user)[1][1] == "'" + title


def test_filters_without_pages(api, make_user, make_post):
    user, word = make_user(), uuid.uuid4().hex
    for _ in range(11):
        make_post(user, title=word)
    make_post(user)
    assert len(export(api, user, f"q={word}")) == 12


def test_tag_filter(api, make_user, make_post):
    user, tag = make_user(), uuid.uuid4().hex[:10]
    tagged = make_post(user)
    make_post(user)
    api("PUT", f"/api/posts/{tagged['id']}/tags", user["token"], tags=[tag])
    assert [r[0] for r in export(api, user, f"tag={tag}")[1:]] == [str(tagged["id"])]


def test_admin_exports_all(api, make_user, make_post, admin):
    word = uuid.uuid4().hex
    ids = [str(make_post(make_user(), title=word)["id"]) for _ in range(2)]
    assert [r[0] for r in export(api, admin, f"all=1&q={word}")[1:]] == ids[::-1]


def test_errors(api, make_user):
    token = make_user()["token"]
    assert api("GET", "/api/posts/export").status_code == 401
    assert api("GET", "/api/posts/export?all=1", token).status_code == 403
    assert api("GET", f"/api/posts/export?q={'a' * 101}", token).status_code == 422
