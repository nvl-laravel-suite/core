<?php

declare(strict_types=1);

namespace Nvl\Support\Tests\Fixtures;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Nvl\Support\Relations\StringMorphMany;
use Nvl\Support\Relations\StringMorphOne;

/**
 * UUID-keyed Eloquent owner model for testing shared string morph relations.
 */
final class StringMorphUuidOwner extends Model
{
    use HasUuids;

    protected $table = 'core_string_morph_uuid_owners';

    protected $guarded = [];

    public $timestamps = false;

    /**
     * @return StringMorphOne<StringMorphChild, $this>
     */
    public function primaryChild(): StringMorphOne
    {
        $related = new StringMorphChild;

        return new StringMorphOne(
            $related->newQuery(),
            $this,
            $related->qualifyColumn('owner_type'),
            $related->qualifyColumn('owner_id'),
            $this->getKeyName(),
        );
    }

    /**
     * @return StringMorphMany<StringMorphChild, $this>
     */
    public function children(): StringMorphMany
    {
        $related = new StringMorphChild;

        return new StringMorphMany(
            $related->newQuery(),
            $this,
            $related->qualifyColumn('owner_type'),
            $related->qualifyColumn('owner_id'),
            $this->getKeyName(),
        );
    }
}
