<?php

/**
 * Test bootstrap for phlix-plugin-anidb.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MIT
 */
declare(strict_types=1);

/**
 * Test bootstrap for phlix-plugin-anidb.
 *
 * Requires Composer's autoloader. The plugin depends on detain/phlix-shared
 * which provides Phlix\Shared\Plugin\LifecycleInterface — no stub needed there.
 *
 * ## Server-interface stub
 *
 * AnidbMetadataProviderAdapter implements the HOST contract
 * `Phlix\Media\Metadata\MetadataProviderInterface`, which lives in the
 * `phlix-server` repo (PSR-4 `Phlix\` => `src/`) — NOT in phlix-shared and NOT
 * in this plugin's vendor. In the resident-memory server runtime the interface
 * resolves via the already-registered server autoloader (see the class docblock
 * on AnidbMetadataProviderAdapter). In CI the server is absent, so we define a
 * minimal stub of the EXACT same FQCN/signature here so the adapter class can
 * load and be exercised.
 *
 * Keep this stub in comment-stripped signature parity with
 * phlix-server/src/Media/Metadata/MetadataProviderInterface.php — headers and
 * docblocks differ by design (upstream MPL vs this repo's MIT stamp); with
 * every comment stripped the two files must be identical. Guarded by
 * tests/Support/MetadataProviderInterfaceTest.php.
 */

require __DIR__ . '/../vendor/autoload.php';

if (!interface_exists(\Phlix\Media\Metadata\MetadataProviderInterface::class, false)) {
    require __DIR__ . '/Stub/MetadataProviderInterface.php';
}
