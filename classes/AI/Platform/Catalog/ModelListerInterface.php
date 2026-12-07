<?php

declare(strict_types=1);

namespace AiConnect\Platform\Catalog;

/**
 * Asks a platform which models it offers. One implementation per API standard, because each
 * standard has its own endpoint, headers and answer shape for it.
 */
interface ModelListerInterface
{
    /**
     * @return list<string> the model ids, sorted and without duplicates
     *
     * @throws ModelListingException when the platform could not be asked or did not answer usefully
     */
    public function listModelIds(): array;
}
