<?php

declare(strict_types=1);

use ShipMonk\ComposerDependencyAnalyser\Config\Configuration;

return (new Configuration())
    // contao-leads is optional, see "suggest" in composer.json
    ->ignoreUnknownClasses(['Terminal42\LeadsBundle\Terminal42LeadsBundle'])
;
