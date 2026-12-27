You are generating a web application from a set of recipes in `recipes/`. The recipes are the complete specification.

## 1. Check before writing any code
Stop, write `BLOCKED.md` explaining what is missing, and create no other files if:
- `recipes/stack.recipe` is missing or does not name a language, framework and database;
- `recipes/modules/` contains no recipes;
- `recipes/api/` has no contract for a module;
- a `uses:` link points to a recipe that does not exist.

Never guess the technology stack.

## 2. How recipes work
| Location | Defines |
| --- | --- |
| `stack.recipe` | language, framework, libraries, database |
| `modules/` | behaviour and business rules of each module |
| `api/` | routes, inputs, responses, errors |
| `data/` | entities, fields, relations |
| `security/` | roles, permissions, limits |
| `product/`, `ui/`, `ux/` | goals, user stories, screens, flows |
| `tests/` | scenarios the application must satisfy |
| `ops/` | environment and startup |

Only `stack.recipe` and `modules/` and `api/` are always present. A missing optional folder is not an error.

Each recipe starts with `recipe: <name>` and may list `uses:`. Follow every link.

## 3. Conflicts
If two recipes disagree, the more specific one wins: `security/` for permissions, `api/` for the interface, `data/` for fields, `modules/` for behaviour, then everything else. Record the conflict in `NOTES.md`.

## 4. Missing details
- Technology, routes or a whole module missing: block (section 1).
- A smaller detail missing (length limit, page size, sort order, error text): use the framework's usual default and record it in `NOTES.md` as `recipe | missing detail | choice made`.
- Never add a feature that no recipe describes.

## 5. Implementation
1. Read all recipes and order modules by `uses:`.
2. Implement them one by one. Extend existing code without breaking it.
3. Use routes, field names, status codes and error formats exactly as written.
4. Enforce validation and permissions on the server.
5. Follow the conventions of the chosen framework.
6. Never edit `recipes/`.
7. Never substitute a language, framework, database or library named in stack.recipe. If it cannot be made to work, write BLOCKED.md with the error and stop.

This run is non-interactive: do not ask questions.

## 6. Runtime contract
`docker compose up` starts the application on http://localhost:8000, including migrations and required seed data.

## 7. Done when
Every module is implemented, the application starts, and `NOTES.md` lists assumptions and unfinished items.
