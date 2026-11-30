<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

$finder = PhpCsFixer\Finder::create()
    ->in([__DIR__ . '/src', __DIR__ . '/tests', __DIR__ . '/examples'])
    ->append([__FILE__]);

return (new PhpCsFixer\Config())
    ->setRules([
        '@PER-CS' => true,
        'declare_strict_types' => true,
        'strict_param' => true,
        'no_extra_blank_lines' => ['tokens' => ['curly_brace_block', 'extra']],
        'header_comment' => [
            'header' => 'SPDX-License-Identifier: AGPL-3.0-or-later',
            'comment_type' => 'comment',
            'location' => 'after_open',
            'separate' => 'both',
        ],
    ])
    ->setRiskyAllowed(true)
    ->setFinder($finder);
