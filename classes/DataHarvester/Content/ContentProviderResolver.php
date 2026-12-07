<?php

declare(strict_types=1);

namespace AiConnect\DataHarvester;

use ilException;

final class ContentProviderResolver
{
    /** @var ObjectContentProviderInterface[] */
    private array $providers;

    /**
     * @param ObjectContentProviderInterface[] $providers
     */
    public function __construct(array $providers)
    {
        $this->providers = $providers;
    }

    /**
     * Every provider this plugin has, in the order they are asked.
     *
     * There are two callers now - the full harvester cron job and the queue cron job that works off
     * the ILIAS events - and a provider list that exists twice is a list that will be added to once.
     * The order is the contract: the first provider that says it supports a type wins.
     */
    public static function default(): self
    {
        return new self([
            new ContainerContentProvider(),
            new ContentPageContentProvider(),
            new WikiContentProvider(),
            new GlossaryContentProvider(),
            new WebLinkContentProvider(),
            new SessionContentProvider(),
            new BlogContentProvider(),
            new LearningSequenceContentProvider(),
            new ForumContentProvider(),
            new DataCollectionContentProvider(),
            new ExerciseContentProvider(),
            new BookingPoolContentProvider(),
            new StudyProgrammeContentProvider(),
            new PollContentProvider(),
            new SurveyContentProvider(),
            new MetadataOnlyContentProvider(),
            new ScormContentProvider(),
            new FileContentProvider(),
            new LearningModuleContentProvider(),
            // Last of all, because it claims every repository object plugin type there is.
            new PluginObjectContentProvider(),
        ]);
    }

    /**
     * @throws ilException
     */
    public function resolve(string $obj_type): ObjectContentProviderInterface
    {
        foreach ($this->providers as $provider) {
            if ($provider->supports($obj_type)) {
                return $provider;
            }
        }

        throw new ilException("No content provider registered for obj_type={$obj_type}");
    }
}
