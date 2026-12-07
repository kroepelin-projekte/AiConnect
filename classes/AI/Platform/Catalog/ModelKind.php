<?php

declare(strict_types=1);

namespace AiConnect\Platform\Catalog;

/**
 * What a model is for, as far as this plugin is concerned.
 *
 * `Other` is what the plugin has no use for - speech, moderation, reranking. It is offered in no
 * select.
 */
enum ModelKind: string
{
    case Chat = 'chat';
    case Embeddings = 'embeddings';
    case Image = 'image';
    case Other = 'other';
}
