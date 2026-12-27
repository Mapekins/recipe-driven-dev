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
                                headers=headers, timeout=10, allow_redirects=False)
    return call


@pytest.fixture
def new_user():
    return lambda: {"name": "Anna", "email": f"{uuid.uuid4().hex}@example.lv", "password": "12345678"}


@pytest.fixture
def account(api, new_user):
    data = new_user()
    response = api("POST", "/api/register", **data)
    assert response.status_code == 201, response.text
    return {**data, **response.json()}
