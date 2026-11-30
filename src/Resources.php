<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

declare(strict_types=1);

namespace PHPExec;

/**
 * Exec's resource list. A resource is any named node; there is no open count
 * and no CloseResource().
 */
final class Resources
{
    /** @var NodeList<Node> */
    private NodeList $resources;

    public function __construct()
    {
        $this->resources = new NodeList();
    }

    /** exec.library AddResource(). */
    public function addResource(Node $resource): void
    {
        $this->resources->enqueue($resource);
    }

    /** exec.library RemResource(). */
    public function remResource(Node $resource): void
    {
        $this->resources->remove($resource);
    }

    /** exec.library OpenResource(). The first resource called $name. */
    public function openResource(string $name): ?Node
    {
        return $this->resources->findName($name);
    }
}
