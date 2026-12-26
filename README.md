# recipe-driven-dev

Generating software from a set of typed, plain-English "recipes" with LLMs.

Course paper at the University of Latvia:
*Programmatūras ģenerēšana no recepšu kopas angļu valodā*.

## Idea

The recipes are the source of truth. `stack.recipe` chooses the language, framework and libraries; the other recipes describe data, API, modules, UI, security and tests without depending on the stack.

## Structure

| Folder | Content |
| --- | --- |
| `recipes/` | recipe set given to the model |
| `generator/` | script that runs generation and writes `recipes.lock` |
| `benchmark/` | hidden HTTP tests and reference implementations |
| `results/` | generated code, logs and metrics of each run |
| `text/` | thesis text |

## Benchmark isolation

Each run happens in a clean workspace **outside this repository**. The model must never see `benchmark/` or earlier `results/`.

## Status

Work in progress.
