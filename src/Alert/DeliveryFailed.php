<?php

namespace App\Alert;

/** A delivery failed with a message that is safe to store (no secrets, no provider payload). */
final class DeliveryFailed extends \RuntimeException
{
}
