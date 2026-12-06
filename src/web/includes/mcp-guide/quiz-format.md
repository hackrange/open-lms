# Question format for `set_quiz_questions`

`set_quiz_questions` **replaces** all questions of the lesson with the list you
send. It is refused once learners have answered the lesson.

Each question is an object:

| Field | Meaning |
|---|---|
| `type` | `single_choice`, `multiple_choice`, `true_false`, `short_text` or `essay` |
| `prompt` | The question, plain text, up to 4000 characters |
| `points` | Number, default 1 |
| `options` | For the three choice types: a list of `{ "label": "...", "correct": true or false }` |

Rules the server enforces:

- `single_choice`: 2 to 12 options, exactly one correct.
- `multiple_choice`: 2 to 12 options, at least one correct.
- `true_false`: exactly two options, `True` and `False`, exactly one correct.
- `short_text` and `essay`: no options. A person grades them.
- In a survey, no option is marked correct.

Example:

```json
{
  "lesson": "<lesson id>",
  "questions": [
    {
      "type": "single_choice",
      "prompt": "Which command lists files, including hidden ones?",
      "points": 1,
      "options": [
        { "label": "ls -a", "correct": true },
        { "label": "ls -l", "correct": false },
        { "label": "pwd", "correct": false }
      ]
    },
    {
      "type": "true_false",
      "prompt": "A file name that starts with a dot is hidden by default.",
      "options": [
        { "label": "True", "correct": true },
        { "label": "False", "correct": false }
      ]
    }
  ]
}
```

Good questions test one idea each, have one clearly best answer, and use wrong
options that a learner with a real misunderstanding would pick. Avoid "all of
the above" and trick wording.
