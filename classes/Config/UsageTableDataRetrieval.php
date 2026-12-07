<?php

declare(strict_types=1);

namespace AiConnect\Config;

use AiConnect\Usage\arTokenUsage;
use Generator;
use ILIAS\Data\Order;
use ILIAS\Data\Range;
use ILIAS\UI\Component\Table\DataRetrieval;
use ILIAS\UI\Component\Table\DataRowBuilder;

class UsageTableDataRetrieval implements DataRetrieval
{
    /**
     * @throws \arException
     */
    public function getRows(DataRowBuilder $row_builder, array $visible_column_ids, Range $range, Order $order, mixed $additional_viewcontrol_data, mixed $filter_data, mixed $additional_parameters): Generator
    {
        [$order_field, $order_direction] = $order->join([], fn($ret, $key, $value) => [$key, $value]);

        $start = $range->getStart();
        $offset = $range->getEnd() - $range->getStart();

        $records = arTokenUsage::orderBy($order_field, $order_direction)
            ->limit($start, $offset)
            ->get();

        /** @var arTokenUsage $record */
        foreach ($records as $record) {
            yield $row_builder->buildDataRow('id', [
                'id' => $record->getId(),
                'date' => date_create_immutable_from_format('Y-m-d', $record->getDate()),
                'plugin' => $record->getPlugin(),
                'model' => $record->getModel(),
                'usage_type' => $record->getUsageType(),
                'user_id' => $record->getUserId(),
                'requests' => $record->getRequests(),
                'input_tokens' => $record->getInputTokens(),
                'output_tokens' => $record->getOutputTokens(),
                'total_tokens' => $record->getTotalTokens(),
                'image_count' => $record->getImageCount(),
            ]);
        }
    }

    public function getTotalRowCount(mixed $additional_viewcontrol_data, mixed $filter_data, mixed $additional_parameters): ?int
    {
        return arTokenUsage::count();
    }
}
