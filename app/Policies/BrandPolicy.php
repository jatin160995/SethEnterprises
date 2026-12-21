<?php

namespace App\Policies;

/** Only the owner manages brands. */
class BrandPolicy extends OwnerOnlyPolicy
{
}
