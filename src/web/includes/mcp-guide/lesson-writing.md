# Writing a text lesson

Send the lesson as HTML in `body_html`. The server cleans it: scripts, styles,
event handlers, forms and frames are removed.

## Allowed markup

Headings `h2` to `h4`, `p`, `ul`, `ol`, `li`, `strong`, `em`, `code`, `pre`,
`blockquote`, `table` with `thead`, `tbody`, `tr`, `th`, `td`, `a` with an
`https` address, and `hr`. Do not use `h1`: the lesson title is the top heading.

## Rules

- Start with one or two sentences that say what the learner will be able to do.
- Use short paragraphs and plain words. Explain a term the first time it
  appears, and add it to the glossary.
- Put every command or code sample in `<pre><code>...</code></pre>`, one
  runnable example per block.
- **Every command must run exactly as written.** No placeholders such as
  `<your-ip>` unless the line above tells the learner what to put there.
- Do not invent output. If you show output, say it is an example.
- End with a short recap or a "try it yourself" exercise.
- Do not embed images, video or outside scripts. The instructor adds media in
  the web editor.
- Do not include secrets, real people's personal data, or working attack
  instructions against systems the learner does not own.
