<?php

namespace AiConnect\DataHarvester;

final class Config
{
    public const int MAX_TOKENS = 4000;
    public const string COLLECTION_NAME = 'ilias_objects';

    // Upper bound of documents indexed within a single cron run (the outer stop condition).
    // Does NOT limit how many documents are held in memory at once - see DOCUMENTS_PER_BATCH_FALLBACK.
    public const int MAX_INDEXED_PER_RUN_FALLBACK = 250;

    public const int EMBEDDING_DIMENSIONS = 1024;

    // How much of a query has to occur literally in a chunk before the lexical half of the hybrid
    // search will consider it a candidate at all.
    //
    // The sparse score is built so that this number is readable: it is the fraction of the query's
    // character trigrams that occur in the chunk, so 0.75 is "three quarters of what was typed is
    // actually in this text" (see AiConnect\Sparse\TrigramSparseVectorizer). It does not depend on
    // document length, embedding model or corpus size, which is why a constant is defensible here.
    //
    // A floor is needed because reciprocal rank fusion is generous to whatever came first in a list:
    // without one, a query that matches nothing lexically still promotes whichever text happens to
    // share a few trigrams with it to rank one, and fusion carries that to the top of the result.
    //
    // 0.75 was measured, not guessed. Over this installation's indexed chunks the queries that have
    // one correct answer score it 0.94 to 1.00, while the best *wrong* chunk of those same queries
    // reaches 0.62 ("Rhabarberkuchen" against an unrelated PDF, on common fragments like "uch" and
    // "che"); pure nonsense reaches 0.14. The threshold sits in the gap, nearer the noise than the
    // signal, so that recall is lost before precision is.
    public const float SPARSE_MIN_SCORE = 0.75;

    // Writing a batch of points and creating a collection are not page requests - they happen in a
    // cron job and in an administration action - so the store is given room to answer. The search
    // has its own, much shorter budget; a slow store must fail rather than block a page.
    public const float STORE_WRITE_TIMEOUT_SECONDS = 30.0;

    // The event listener deletes points while a user waits for the page that deleted the object, so
    // it gets a fraction of the budget above. A store that does not answer within it leaves the
    // points where they are, and the orphan sweep in the next harvester run removes them - the
    // deletion is late, never lost. Blocking somebody's request for half a minute to be a few
    // minutes earlier would be the wrong trade.
    public const float EVENT_DELETE_TIMEOUT_SECONDS = 5.0;

    // How large a moved subtree may be before the event listener stops queueing it object by
    // object. Moving a container changes the repository path of everything below it, and the path
    // is an input to every source hash, so all of them have to be re-indexed - but a move of the
    // top of a large installation would otherwise write tens of thousands of queue rows inside the
    // request that moved it. Above this the move is left to the full harvester run, which finds
    // exactly the same objects changed.
    public const int EVENT_MAX_SUBTREE_SIZE = 500;

    // How many documents are accumulated in memory before being flushed to the vectorizer/store
    // in one go (Symfony AI Store's DocumentIndexer confusingly calls this "chunk_size" too - not
    // to be confused with CHUNK_SIZE_FALLBACK below, which is the *text* chunk size in characters).
    // Kept low by default because we can't predict how much memory a single ILIAS object's
    // extracted content needs (e.g. a large PDF).
    public const int DOCUMENTS_PER_BATCH_FALLBACK = 20;

    public const int CHUNK_SIZE_FALLBACK = 1000;
    public const int OVERLAP_FALLBACK = 200;
    public const int TOP_K_FALLBACK = 5;

    // Files larger than this are not read/parsed for content extraction (only metadata is
    // indexed) to avoid a single object exhausting the memory limit on its own - e.g. the Smalot
    // PDF parser can use many times a PDF's file size in memory while parsing it.
    public const int MAX_FILE_SIZE_MB_FALLBACK = 20;

    // If memory usage crosses this percentage of memory_limit during a run, the current batch is
    // flushed and the run stops gracefully instead of risking a fatal "Allowed memory size
    // exhausted" crash. The content-hash-based skip logic means the next cron run picks up
    // where this one left off.
    public const int MEMORY_GUARD_THRESHOLD_PERCENT = 80;

    // Hard cap (in characters) on the raw text a single object may contribute, applied while
    // content is being accumulated (e.g. per learning module page, per SCORM file) AND as a final
    // safety net in AbstractContentProvider::buildLoadedContent(). Objects made of many small
    // pieces (a learning module with hundreds of pages, a SCORM package with many files) can
    // otherwise grow unbounded even though no single piece is individually oversized.
    public const int MAX_CONTENT_CHARS_FALLBACK = 400_000;

    // Per-stream decompression limit (bytes) for the Smalot PDF parser. PDFs are not memory-heavy
    // because of their *text* - a small/text-sparse PDF can still contain large compressed image
    // streams, and Smalot decodes those while parsing regardless of how much text ends up being
    // extracted. Without this, a single pathological stream (e.g. a scanned high-res page) can
    // exhaust the memory limit no matter how small max_file_size_mb / max_content_chars are set.
    public const int PDF_DECODE_MEMORY_LIMIT_BYTES = 30 * 1024 * 1024;

    public static function buildPdfParserConfig(): \Smalot\PdfParser\Config
    {
        $config = new \Smalot\PdfParser\Config();
        // We only ever call ->getText(), never touch embedded images - discarding decoded image
        // bytes instead of retaining them cuts memory usage substantially for image-heavy PDFs.
        $config->setRetainImageContent(false);
        $config->setDecodeMemoryLimit(self::PDF_DECODE_MEMORY_LIMIT_BYTES);

        return $config;
    }
}
