-- Phase 3: keep one saved reading position per book *and* format
-- (e.g. a book with both an EPUB and a PDF remembers where you were in each).
-- The new composite unique key is added first so the book_id foreign key always has a supporting index.

ALTER TABLE `reading_progress` ADD UNIQUE KEY `uq_reading_progress_book_format` (`book_id`, `format`);

ALTER TABLE `reading_progress` DROP INDEX `uq_reading_progress_book`;
