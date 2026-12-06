# Glossary terms for `set_glossary_terms`

Each term is `{ "term": "...", "aliases": "...", "definition": "..." }`.

- `term`: the word or phrase, at least two characters.
- `aliases`: other spellings, separated by commas. Optional.
- `definition`: one to three plain sentences. Plain text, no HTML.

Sending a term that already exists updates it, so the same list can be sent
again after corrections. The result lists any term that was refused and why.
Terms are highlighted in lesson text automatically, so define each term the way
the lessons use it.
