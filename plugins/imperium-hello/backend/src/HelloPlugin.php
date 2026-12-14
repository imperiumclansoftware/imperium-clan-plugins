<?php

declare(strict_types=1);

namespace Plugin\Imperium\Hello;

use App\Plugin\Sdk\AbstractPlugin;

/** Les classes de backend/src sont enregistrées comme services (autowire + autoconfigure) par AbstractPlugin. */
final class HelloPlugin extends AbstractPlugin
{
}
