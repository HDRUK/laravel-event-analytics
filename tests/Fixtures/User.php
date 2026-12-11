<?php

namespace Hdruk\EventAnalytics\Tests\Fixtures;

use Illuminate\Foundation\Auth\User as Authenticatable;

/** A product's user model: an authenticatable Eloquent model, so it can be a causer or a subject. */
class User extends Authenticatable {}
