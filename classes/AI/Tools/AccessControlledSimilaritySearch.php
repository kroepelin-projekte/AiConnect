<?php

namespace AiConnect\Tools;

use Symfony\AI\Agent\Bridge\SimilaritySearch\SimilaritySearch;

final class AccessControlledSimilaritySearch
{
    private \ilAccessHandler $accessChecker;

    public function __construct(
        private readonly SimilaritySearch $inner,
    ) {
        global $DIC;
        $this->accessChecker = $DIC->access();
    }

    public function __invoke(string $searchTerm): string
    {
        // Since Symfony AI 1.0 the tool returns its documents instead of keeping them for
        // getUsedDocuments(), which is gone.
        $result = ($this->inner)($searchTerm);

        $filteredDocuments = [];
        $ref_ids_with_access = [];
        foreach ($result->getDocuments() as $document) {
            $ref_id = (int) $document->getMetadata()['ref_id'];

            // Continue in chunks with a ref_id that has already been checked
            if (in_array($ref_id, $ref_ids_with_access)) {
                $filteredDocuments[] = $document;
                continue;
            }

            if ($this->accessChecker->checkAccess('read', '', $ref_id)) {
                $ref_ids_with_access[] = $ref_id;
                $filteredDocuments[] = $document;
            }
        }

        if ([] === $filteredDocuments) {
            return 'No results found';
        }

        $output = 'Found documents with following information:' . \PHP_EOL;
        foreach ($filteredDocuments as $document) {
            $output .= json_encode($document->getMetadata()) . \PHP_EOL;
        }

        return $output;
    }
}
