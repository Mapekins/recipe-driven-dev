import os
import uuid

import pytest
import requests

BASE = os.getenv("BASE_URL", "http://localhost:8000")


@pytest.fixture
def api():
    def call(method, path, token=None, **body):
        headers = {"Accept": "application/json"}
        if token:
            headers["Authorization"] = f"Bearer {token}"
        return requests.request(method, BASE + path, json=body or None,
                                headers=headers, timeout=30, allow_redirects=False)
    return call


@pytest.fixture
def new_user():
    return lambda: {"name": "Anna", "email": f"{uuid.uuid4().hex}@example.lv", "password": "12345678"}


@pytest.fixture
def account(api, new_user):
    data = new_user()
    response = api("POST", "/api/register", **data)
    assert response.status_code == 201, response.text[:200]
    return {**data, **response.json()}


@pytest.fixture
def make_user(api, new_user):
    def make():
        data = new_user()
        response = api("POST", "/api/register", **data)
        assert response.status_code == 201, response.text[:200]
        return {**data, **response.json()}
    return make


@pytest.fixture
def make_post(api):
    def make(user, title="Title", body="Body"):
        response = api("POST", "/api/posts", user["token"], title=title, body=body)
        assert response.status_code == 201, response.text[:200]
        return response.json()
    return make
