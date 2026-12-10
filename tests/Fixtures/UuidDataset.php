<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** A product model with a UUID primary key, a string the morph columns store as it is. */
class UuidDataset extends Model
{
    use HasUuids;
}
