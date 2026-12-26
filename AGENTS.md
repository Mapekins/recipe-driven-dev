# Project context

You are helping build `recipe-driven-dev`, a course paper project at the University of Latvia by Mareks Vasiļevskis.
Title: "Programmatūras ģenerēšana no recepšu kopas angļu valodā" (generating software from a set of recipes in English).
Deadline: final upload 2027-01-21 16:00 (Europe/Riga). Benchmark freeze: 2027-01-07.

## Idea
Typed plain-English recipes are the source of truth; an LLM generates the application from them.

- `recipes/stack.recipe`: language, framework, libraries, database
- `recipes/product/`, `data/`, `api/`, `modules/`, `ui/`, `ux/`, `security/`, `tests/`, `ops/`
- Every fact lives in exactly one recipe; others reference it with `uses:`
- Only `stack.recipe` may depend on the technology
- `recipes.lock`: SHA-256 of each recipe, model version, files created

## Research questions
1. How accurately do models turn recipes into working functionality?
2. Agent vs single API call, commercial vs open models
3. Effect of detail level: L1 (stack + modules + api), L2 (+ data, security), L3 (all)
4. Portability to another stack by swapping `stack.recipe`
5. Agreement between automated and manual evaluation

## Experiment
- 10 modules: auth, posts, comments, search, roles, tags, file upload, pagination/sorting, notifications, CSV export
- Configurations: A Claude Code, B Codex, C single API call (Qwen), D Qwen in an agent; 3 runs each
- Hidden tests are black-box HTTP tests in pytest, independent of the stack
- Each run uses a clean workspace outside this repository; the generating model never sees `benchmark/`, `results/` or this file

## Repository
`recipes/`, `generator/`, `benchmark/`, `results/`, `text/`

## How to work
- Keep code concise and simple; prefer small readable scripts
- Ask before changing the recipe format or anything in `benchmark/` after the freeze
- Never invent results, measurements or literature references
- Explain in Russian; write code, comments and recipes in English; thesis text in Latvian
