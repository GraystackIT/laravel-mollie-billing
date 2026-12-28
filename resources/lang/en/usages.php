<?php

declare(strict_types=1);

// Usage type display names. Keys must match the usage type slugs
// used in mollie-billing-plans.php (e.g. 'Tokens', 'SMS').
// If a key is missing, ucfirst($type) is used as fallback.

return [
    // 'Tokens' => 'AI Tokens',
    // 'SMS' => 'SMS Messages',

    // One unit, where a price is per unit ("+€0.10/Token"). Without a `_unit` entry the
    // display name is used; only "Tokens" becomes "Token" by itself.
    // 'Tokens_unit' => 'AI Token',
];
