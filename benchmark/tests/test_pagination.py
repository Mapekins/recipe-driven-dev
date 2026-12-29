import uuid

import pytest


@pytest.fixture
def many(api, make_user, make_post):
    user, word = make_user(), uuid.uuid4().hex
    posts = [make_post(user, title=f"{word} {i}") for i in range(12)]
    return user, word, [p["id"] for p in posts]


def listed(api, query):
    response = api("GET", f"/api/posts?{query}")
    assert response.status_code == 200, response.text[:200]
    return [p["id"] for p in response.json()["data"]], response.json()["meta"]


def test_default_page(api, many):
    _, word, ids = many
    page, meta = listed(api, f"q={word}")
    assert page == ids[::-1][:10]
    assert meta == {"page": 1, "per_page": 10, "total": 12}


def test_second_page_and_beyond(api, many):
    _, word, ids = many
    assert listed(api, f"q={word}&page=2")[0] == ids[::-1][10:]
    assert listed(api, f"q={word}&page=9") == ([], {"page": 9, "per_page": 10, "total": 12})


@pytest.mark.parametrize("query", ["page=0", "page=x", "per_page=0", "per_page=51", "sort=random"])
def test_invalid_parameters(api, query):
    assert api("GET", f"/api/posts?{query}").status_code == 422


def test_sort_oldest(api, many):
    _, word, ids = many
    assert listed(api, f"q={word}&sort=oldest&per_page=3")[0] == ids[:3]


def test_sort_most_commented(api, many):
    user, word, ids = many
    for post, count in ((ids[2], 2), (ids[5], 1), (ids[7], 1)):
        for _ in range(count):
            api("POST", f"/api/posts/{post}/comments", user["token"], text="x")
    assert listed(api, f"q={word}&sort=most_commented&per_page=4")[0] == [ids[2], ids[7], ids[5], ids[11]]


def test_tag_filter_total(api, many):
    user, _, ids = many
    tag = uuid.uuid4().hex[:10]
    for post in ids[:3]:
        api("PUT", f"/api/posts/{post}/tags", user["token"], tags=[tag])
    page, meta = listed(api, f"tag={tag}&per_page=2&sort=oldest")
    assert page == ids[:2]
    assert meta["total"] == 3


def test_comments_are_paged(api, make_user, make_post):
    user = make_user()
    url = f"/api/posts/{make_post(user)['id']}/comments"
    ids = [api("POST", url, user["token"], text="x").json()["id"] for _ in range(3)]
    response = api("GET", f"{url}?per_page=2&page=2").json()
    assert [c["id"] for c in response["data"]] == ids[2:]
    assert response["meta"] == {"page": 2, "per_page": 2, "total": 3}
