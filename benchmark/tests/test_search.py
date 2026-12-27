import uuid

import pytest


@pytest.fixture
def found(api, make_user, make_post):
    word, user = uuid.uuid4().hex, make_user()
    in_title = make_post(user, title=f"About {word}")
    in_body = make_post(user, body=f"Text {word} text")
    make_post(user, title="Unrelated")
    return word, [in_body, in_title]


def search(api, text):
    return api("GET", f"/api/posts?q={text}")


def test_matches_title_and_body_newest_first(api, found):
    word, posts = found
    assert search(api, word).json()["data"] == posts


def test_ignores_case(api, found):
    word, posts = found
    assert search(api, word.upper()).json()["data"] == posts


def test_no_match(api):
    assert search(api, uuid.uuid4().hex).json()["data"] == []


@pytest.mark.parametrize("wildcard", ["%25", "_"])
def test_wildcards_are_literal(api, found, wildcard):
    word, _ = found
    assert search(api, word[:10] + wildcard + word[11:]).json()["data"] == []


def test_empty_returns_all(api, found):
    _, posts = found
    assert all(p in search(api, "").json()["data"] for p in posts)


def test_too_long(api):
    assert search(api, "a" * 101).status_code == 422
