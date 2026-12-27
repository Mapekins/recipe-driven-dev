import pytest


@pytest.fixture
def admin(api):
    response = api("POST", "/api/login", email="admin@example.lv", password="admin-password")
    assert response.status_code == 200, response.text[:200]
    return response.json()


@pytest.fixture
def make_role(api, admin, make_user):
    def make(role):
        user = make_user()
        response = api("PUT", f"/api/users/{user['user']['id']}/role", admin["token"], role=role)
        assert response.json() == {"id": user["user"]["id"], "role": role}, response.text[:200]
        return user
    return make


def role_of(api, user):
    return api("GET", "/api/me/role", user["token"]).json()["role"]


def test_seeded_admin(api, admin):
    assert role_of(api, admin) == "admin"


def test_role_at_registration_is_ignored(api, new_user):
    user = api("POST", "/api/register", **new_user(), role="admin").json()
    assert role_of(api, user) == "user"


@pytest.mark.parametrize("who", ["user", "moderator"])
def test_only_admin_changes_roles(api, make_role, make_user, who):
    target = make_user()["user"]["id"]
    response = api("PUT", f"/api/users/{target}/role", make_role(who)["token"], role="moderator")
    assert response.status_code == 403


def test_role_change_errors(api, admin, make_user):
    target = make_user()["user"]["id"]
    assert api("PUT", f"/api/users/{target}/role", role="admin").status_code == 401
    assert api("PUT", f"/api/users/{target}/role", admin["token"], role="boss").status_code == 422
    assert api("PUT", "/api/users/999999999/role", admin["token"], role="user").status_code == 404
    assert api("PUT", f"/api/users/{admin['user']['id']}/role", admin["token"], role="user").status_code == 403


@pytest.mark.parametrize("who", ["moderator", "admin"])
def test_staff_deletes_any_post_and_comment(api, make_role, make_user, make_post, who):
    staff, post = make_role(who), make_post(make_user())
    comment = api("POST", f"/api/posts/{post['id']}/comments", make_user()["token"], text="x").json()
    assert api("DELETE", f"/api/comments/{comment['id']}", staff["token"]).status_code == 204
    assert api("DELETE", f"/api/posts/{post['id']}", staff["token"]).status_code == 204


def test_moderator_cannot_edit(api, make_role, make_user, make_post):
    post = make_post(make_user())
    response = api("PUT", f"/api/posts/{post['id']}", make_role("moderator")["token"], title="x", body="x")
    assert response.status_code == 403
