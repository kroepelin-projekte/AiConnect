<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

use ScormModuleTextExtractor;

final class ScormContentProvider extends AbstractContentProvider
{
    private const string TYPE = 'sahs';
    private const string SOURCE_HASH_VERSION = 'scorm-provider-v1';


    public function supports(string $obj_type): bool
    {
        return $obj_type === self::TYPE;
    }

    public function load(int $ref_id): LoadedContent
    {
        $obj = $this->getObject($ref_id);

        $title = $obj->getTitle();
        $description = $obj->getDescription();
        $type = $obj->getType();

        $raw_content = $this->initObjectContent($obj);

        // Object specific content
        if ($obj instanceof \ilObjSAHSLearningModule) {
            $scorm_dir = $obj->getDataDirectory();

            $max_file_size_mb = (int) $this->settings->get('max_file_size_mb', (string) Config::MAX_FILE_SIZE_MB_FALLBACK);
            $extractor = new ScormModuleTextExtractor(
                scormPath: $scorm_dir,
                maxContentChars: $this->getMaxContentChars(),
                maxPdfFileSizeBytes: $max_file_size_mb > 0 ? $max_file_size_mb * 1024 * 1024 : null,
            );
            $raw_content .= $extractor->extractRawContent();
        }

        return $this->buildLoadedContent(
            ref_id: $ref_id,
            obj_type: $type,
            url: $this->getUrl($ref_id, $type),
            title: $title,
            description: $description,
            raw_text: $raw_content,
            metadata: [
                'ref_id' => $ref_id,
                'type' => $type,
            ],
        );
    }

    public function getSourceHash(int $ref_id): ?string
    {
        $obj = $this->getObject($ref_id);

        if ($obj instanceof \ilObjSAHSLearningModule) {
            $scorm_dir = $obj->getDataDirectory();

            // A broken/incomplete SCORM import (extraction failed, package never uploaded, ...)
            // can leave the data directory without an imsmanifest.xml. Fall back to a marker
            // instead of letting file_get_contents() throw and failing the whole harvester run
            // for this object - load() already tolerates a missing directory the same way.
            $manifest = $scorm_dir . '/imsmanifest.xml';
            $manifest_content = is_file($manifest)
                ? (file_get_contents($manifest) ?: 'unreadable-manifest')
                : 'missing-manifest';

            $roles_with_read_access = $this->getRolesWithReadAccess($ref_id);
            if (empty($roles_with_read_access)) {
                $roles = '';
            } else {
                $roles = implode(', ', $roles_with_read_access);
            }

            return $this->hashValues(
                self::SOURCE_HASH_VERSION,
                static::CONTENT_VERSION,
                $this->offlineMarker($ref_id),
                (string) $ref_id,
                (string) $obj->getTitle(),
                (string) $obj->getDescription(),
                (string) $scorm_dir,
                (string) $roles,
                $manifest_content,
            );
        }

        return $this->hashValues(
            self::SOURCE_HASH_VERSION,
            static::CONTENT_VERSION,
            $this->offlineMarker($ref_id),
            (string) $ref_id,
            (string) $obj->getTitle(),
            (string) $obj->getDescription(),
            'missing-scorm-dir',
        );
    }
}
