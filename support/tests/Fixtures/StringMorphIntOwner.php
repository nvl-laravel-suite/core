<?php

declare(strict_types=1);

namespace Nvl\Support\Tests\Fixtures;

use Illuminate\Database\Eloquent\Model;
use Nvl\Support\Relations\StringMorphMany;

/**
 * Integer-keyed Eloquent owner model for testing shared string morph relations.
 */
final class StringMorphIntOwner extends Model
{
    protected $table = 'core_string_morph_int_owners';

    protected $guarded = [];

    public $timestamps = false;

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
