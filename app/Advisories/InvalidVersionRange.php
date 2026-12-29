<?php

namespace App\Advisories;

use InvalidArgumentException;

/** A range an admin typed or GitHub sent that can't be judged; the message says why. */
final class InvalidVersionRange extends InvalidArgumentException {}
