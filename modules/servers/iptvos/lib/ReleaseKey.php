<?php
// The IPTV OS release key (deploy/release-signing.pub, raw ed25519, base64):
// a module update from the panel is only taken when the panel's
// WHMCS-SHA256SUMS carries this key's signature (ping's whmcs_module:
// sha256sums, signature) and lists the zip with its SHA-256. Checked against
// deploy/release-signing.pub by the panel's tests (core/internal/whmcsmod).

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class ReleaseKey
{
    public const ED25519 = '+IeKGXhGwG6yYBZf4kBLrF10csqHoZ0iw4mc7n95O+Y=';
}
