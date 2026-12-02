<?php
declare(strict_types=1);

namespace MyPHP\Data;

use Attribute;

/** A public property of a #[Model] that is not stored, as SwiftData's @Transient: a context neither saves nor loads it. */
#[Attribute(Attribute::TARGET_PROPERTY)]
final class Transient {}
