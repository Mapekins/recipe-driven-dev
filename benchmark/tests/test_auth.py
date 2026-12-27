import pytest


def login(api, account, password=None):
    return api("POST", "/api/login", email=account["email"], password=password or account["password"])


def test_register_returns_user_and_token(account):
    assert account["token"]
    assert set(account["user"]) == {"id", "name", "email"}
    assert account["user"]["email"] == account["email"]


@pytest.mark.parametrize("field, value", [
    ("name", ""),
    ("name", "a" * 256),
    ("email", "not-an-email"),
    ("password", "1234567"),
])
def test_register_rejects_invalid_input(api, new_user, field, value):
    response = api("POST", "/api/register", **{**new_user(), field: value})
    assert response.status_code == 422
    assert isinstance(response.json()["message"], str)
    assert isinstance(response.json()["errors"][field], list)


def test_register_rejects_used_email(api, account):
    response = api("POST", "/api/register", name="B", email=account["email"], password="12345678")
    assert response.status_code == 422
    assert "email" in response.json()["errors"]


def test_login_returns_working_token(api, account):
    response = login(api, account)
    assert response.status_code == 200
    assert api("GET", "/api/me", response.json()["token"]).status_code == 200


def test_login_rejects_wrong_password(api, account):
    response = login(api, account, "wrong-password")
    assert response.status_code == 401
    assert isinstance(response.json()["message"], str)


def test_me_returns_profile(api, account):
    response = api("GET", "/api/me", account["token"])
    assert response.status_code == 200
    assert response.json() == account["user"]


@pytest.mark.parametrize("method, path", [("GET", "/api/me"), ("POST", "/api/logout")])
@pytest.mark.parametrize("token", [None, "invalid"])
def test_protected_routes_require_token(api, method, path, token):
    assert api(method, path, token).status_code == 401


def test_logout_invalidates_token(api, account):
    assert api("POST", "/api/logout", account["token"]).status_code == 204
    assert api("GET", "/api/me", account["token"]).status_code == 401


def test_five_failures_block_even_correct_password(api, account):
    failures = [login(api, account, "wrong-password").status_code for _ in range(5)]
    assert failures == [401] * 5
    assert login(api, account).status_code == 429


def test_successful_login_resets_counter(api, account):
    [login(api, account, "wrong-password") for _ in range(4)]
    assert login(api, account).status_code == 200
    [login(api, account, "wrong-password") for _ in range(4)]
    assert login(api, account).status_code == 200
