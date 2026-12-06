-- =============================================================================
-- 1.0.100  Mark the lesson PDFs the builder generated
-- Author: Tim Rice
--
-- Idempotent.  lesson_pdf_for holds the lesson a PDF was generated for.  The
-- builder refreshes only a file carrying its own lesson's mark, so a PDF an
-- author attached is never rewritten or renamed.
-- =============================================================================
ALTER TABLE media_assets ADD COLUMN IF NOT EXISTS lesson_pdf_for BIGINT UNSIGNED NULL;

-- Earlier builds: claim a recorded PDF only when it has no uploader and still
-- carries the generated name.  Anything else is left alone and the next build
-- attaches a fresh PDF beside it.
UPDATE media_assets m
  JOIN lesson_pdfs p ON p.media_asset_id = m.id
  JOIN lessons l ON l.id = p.lesson_id
   SET m.lesson_pdf_for = l.id
 WHERE m.lesson_pdf_for IS NULL
   AND m.kind = 'pdf'
   AND m.uploaded_by IS NULL
   AND TRIM(l.title) <> ''
   AND m.original_name = CONCAT(LEFT(REGEXP_REPLACE(REGEXP_REPLACE(TRIM(l.title), '[/\\\\"\\r\\n\\t]', ' '), '\\s+', ' '), 200), '.pdf');
