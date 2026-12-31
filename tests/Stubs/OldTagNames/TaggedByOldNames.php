<?php

declare(strict_types=1);

namespace Laraplate\CMS\Tests\Stubs\OldTagNames;

use Illuminate\Database\Eloquent\Model;
use Laraplate\CMS\Contracts\Taggable;
use Laraplate\CMS\Helpers\HasTags;

/**
 * A model of an application written before the tags moved to Core: it names the contract and the trait of the CMS.
 */
final class TaggedByOldNames extends Model implements Taggable
{
    use HasTags;

    protected $table = 'old_tag_names';
}
