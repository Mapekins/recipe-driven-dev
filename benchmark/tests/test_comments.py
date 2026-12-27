import pytest


@pytest.fixture
def scene(api, make_user, make_post):
    owner, commenter = make_user(), make_user()
    post = make_post(owner)
    url = f"/api/posts/{post['id']}/comments"
    response = api("POST", url, commenter["token"], text="Hello")
    assert response.status_code == 201, response.text[:200]
    return {"owner": owner, "commenter": commenter, "post": post, "url": url, "comment": response.json()}


def test_comment_shape(scene):
    assert set(scene["comment"]) == {"id", "text", "author", "created_at"}
    assert scene["comment"]["author"]["id"] == scene["commenter"]["user"]["id"]


def test_list_is_oldest_first(api, scene):
    second = api("POST", scene["url"], scene["owner"]["token"], text="Second").json()
    assert api("GET", scene["url"]).json()["data"] == [scene["comment"], second]


@pytest.mark.parametrize("text", ["", "a" * 1001])
def test_invalid_text(api, scene, text):
    assert api("POST", scene["url"], scene["commenter"]["token"], text=text).status_code == 422


def test_comment_requires_login(api, scene):
    assert api("POST", scene["url"], text="x").status_code == 401


def test_missing_post(api, make_user):
    assert api("GET", "/api/posts/999999999/comments").status_code == 404
    assert api("POST", "/api/posts/999999999/comments", make_user()["token"], text="x").status_code == 404


@pytest.mark.parametrize("who", ["commenter", "owner"])
def test_allowed_to_delete(api, scene, who):
    assert api("DELETE", f"/api/comments/{scene['comment']['id']}", scene[who]["token"]).status_code == 204
    assert api("GET", scene["url"]).json()["data"] == []


def test_stranger_cannot_delete(api, scene, make_user):
    path = f"/api/comments/{scene['comment']['id']}"
    assert api("DELETE", path, make_user()["token"]).status_code == 403
    assert api("DELETE", path).status_code == 401


def test_deleting_post_deletes_comments(api, scene):
    api("DELETE", f"/api/posts/{scene['post']['id']}", scene["owner"]["token"])
    path = f"/api/comments/{scene['comment']['id']}"
    assert api("DELETE", path, scene["commenter"]["token"]).status_code == 404
