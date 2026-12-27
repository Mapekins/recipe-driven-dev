import uuid

import pytest


@pytest.fixture
def tagged(api, make_user, make_post):
    user = make_user()
    post = make_post(user)
    return user, post, f"/api/posts/{post['id']}/tags", uuid.uuid4().hex[:10]


def put(api, url, user, tags):
    return api("PUT", url, user["token"], tags=tags)


def test_tags_are_normalized_and_sorted(api, tagged):
    user, _, url, name = tagged
    response = put(api, url, user, [f" Z-{name} ", f"a-{name}", f"A-{name}"])
    assert response.json() == {"tags": [f"a-{name}", f"z-{name}"]}
    assert api("GET", url).json() == response.json()


def test_tags_are_replaced_and_cleared(api, tagged):
    user, _, url, name = tagged
    put(api, url, user, [name])
    assert put(api, url, user, ["b" + name]).json() == {"tags": ["b" + name]}
    assert put(api, url, user, []).json() == {"tags": []}


@pytest.mark.parametrize("tags", [["a", "b", "c", "d", "e", "f"], ["a" * 31], ["two words"], [""]])
def test_invalid_tags(api, tagged, tags):
    user, _, url, _ = tagged
    assert put(api, url, user, tags).status_code == 422


def test_permissions(api, tagged, make_user):
    _, _, url, name = tagged
    assert api("PUT", url, tags=[name]).status_code == 401
    assert put(api, url, make_user(), [name]).status_code == 403
    assert api("GET", "/api/posts/999999999/tags").status_code == 404


def test_tag_list_counts_only_used(api, tagged, make_post):
    user, post, url, name = tagged
    other = make_post(user)
    put(api, url, user, [name])
    put(api, f"/api/posts/{other['id']}/tags", user, [name])
    assert {"name": name, "posts_count": 2} in api("GET", "/api/tags").json()["data"]
    put(api, url, user, [])
    api("DELETE", f"/api/posts/{other['id']}", user["token"])
    assert name not in [t["name"] for t in api("GET", "/api/tags").json()["data"]]


def test_filter_by_tag_and_text(api, tagged, make_post):
    user, post, url, name = tagged
    other = make_post(user, title=f"Special {name}")
    put(api, url, user, [name])
    put(api, f"/api/posts/{other['id']}/tags", user, [name])
    assert api("GET", f"/api/posts?tag={name.upper()}").json()["data"] == [other, post]
    assert api("GET", f"/api/posts?tag={name}&q=special").json()["data"] == [other]
