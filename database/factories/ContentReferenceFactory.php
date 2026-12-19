<?php

declare(strict_types=1);

namespace Laraplate\CMS\Database\Factories;

use Laraplate\CMS\Models\Content;
use Laraplate\CMS\Models\ContentReference;
use Laraplate\Core\Overrides\Factory;
use Override;

/**
 * @extends Factory<ContentReference>
 */
final class ContentReferenceFactory extends Factory
{
    #[Override]
    protected $model = ContentReference::class;

    public function withoutUrl(): static
    {
        return $this->state(fn (): array => [
            'url' => null,
        ]);
    }

    #[Override]
    protected function definitionsArray(): array
    {
        return [
            'content_id' => Content::factory(),
            'label' => fake()->company(),
            'url' => fake()->optional()->url(),
            'order_column' => 0,
        ];
    }
}
