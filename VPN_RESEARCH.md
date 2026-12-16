# VPN Source Research

Research notes comparing the VPN sources in the Go app
(`mandato-projects/painless-update-geoip-dbs`, `src/update-vpn.go`) with
[disposable/cloud-ip-ranges](https://github.com/disposable/cloud-ip-ranges) and its
crawler [disposable/cloud-ip-ranges-crawler](https://github.com/disposable/cloud-ip-ranges-crawler).

Started: 2026-12-16. All numbers are single snapshots taken that day. Re-run before relying on them.

## Status and caveats

- The disposable `SOURCES.md` was only read about 80% verbatim. The crawler's `src/cloud_ip_ranges.py`
  was read about 68% verbatim (the last ~18K characters, mostly methods and `main()`, were not read).
  The crawler's source modules (`asn.py`, `http.py`, `cycletls.py`, `seed_cidr.py`, `transforms/`) were not read.
- The mapping from small ASNs to VPN brands (Octovpn, VPNtranet, Nexeon and others) is not verified.
  Registry data shows who owns an ASN, not what traffic uses it.
- gluetun-servers lists only the servers exposed in OpenVPN configs. It is a floor, not a full list of exits.
- Licensing and reuse terms of the third-party data were not checked.

## Key links

- gluetun-servers: https://github.com/qdm12/gluetun-servers
  - Per provider: `https://raw.githubusercontent.com/qdm12/gluetun-servers/main/pkg/servers/<provider>.json`
  - Shape: `{"servers":[{"vpn","country","hostname","ips":[...]}]}`
- ipverse ASN data used by the Go app: `https://raw.githubusercontent.com/ipverse/as-ip-blocks/master/as/<ASN>/aggregated.json`
- RIPEstat (needed `stat.ripe.net` and `rdap.db.ripe.net` added to the session's allowed hosts):
  `https://stat.ripe.net/data/as-overview/data.json?resource=AS<n>` and `.../announced-prefixes/...`

## The crawler's proxy-category providers (27)

All carry `category: "proxy"` (other values: `misc` for Starlink and Cloudflare WARP, `cloud` as the default).

**From gluetun-servers (17):** protonvpn, surfshark, cyberghost, expressvpn, fastestvpn, giganews,
hidemyass, ipvanish, ovpn, privado, privatevpn, purevpn, slickvpn, torguard, vpn_unlimited,
vpnsecure, vyprvpn.

**From the provider's own API or list (7):** mullvad, nordvpn, private_internet_access, ivpn, airvpn,
windscribe, tor.

**From an ASN lookup (3):** gsl_networks (AS137409), stormycloud (AS400226), host_universal (AS136557).

## Provider coverage comparison

### In the crawler but not in the Go app

AirVPN, FastestVPN, HideMyAss, IPVanish, IVPN, OVPN, Privado, PrivateVPN, PureVPN, SlickVPN,
TorGuard, VPN Unlimited, VPNSecure, VyprVPN, Windscribe, StormyCloud (AS400226),
Host Universal (AS136557), Giganews (a Usenet provider, not strictly VPN).

Borderline, outside the proxy category: Cloudflare WARP, Zscaler.

Note: the Go app already includes AS137409 but labels it NordVPN. The crawler treats it as a separate
provider, GSL Networks. The registry shows it as an Australian ISP / transit provider. Needs a decision.

### In the Go app but not in the crawler's proxy list

TunnelBear, open proxies (TheSpeedX socks4/socks5/http lists), VPNtranet, Octovpn / Xbox VPN,
3xktech, Unredacted, Bullet Proof VPN, VPNLand / VPNWholesaler, Checkpoint / Perimeter 81,
Goose VPN, iomart. Apple iCloud Private Relay is in the crawler too, but inferred to be under `cloud`.

### In both, with different sources

| Provider | Go app | Crawler |
|---|---|---|
| Mullvad | API plus AS216025 | API |
| NordVPN | API plus 8 ASNs | API |
| PIA | X4BNet list, IPv4 only | Official server list (v6 endpoint) |
| ProtonVPN | tn3w list, IPv4 only | gluetun |
| ExpressVPN | AS206092 only | gluetun |
| CyberGhost | AS44679 only | gluetun |
| Surfshark | AS209854 only | gluetun |
| Tor | Bulk exit list plus AS60729 | Bulk exit list |

## IP-level comparison: Go app vs gluetun-servers

| | ExpressVPN | CyberGhost | Surfshark | ProtonVPN |
|---|---|---|---|---|
| Go app source | AS206092 | AS44679 | AS209854 | tn3w list (single IPs) |
| Go app IPv4 | 209 prefixes (60,160 addrs) | 19 prefixes (9,472 addrs) | 69 prefixes (93,952 addrs) | 659 IPs |
| Go app IPv6 | none | 1 prefix | 21 prefixes | none |
| gluetun IPv4 IPs | 439 | 2,294 | 672 | 1,167 |
| gluetun IPv6 IPs | 0 | 0 | 0 | 580 |
| gluetun IPv4 covered by Go app | 107 (24%) | 0 (0%) | 238 (35%) | 473 (41%) |
| gluetun IPv4 missing from Go app | 332 | 2,294 | 434 | 694 |

- ExpressVPN: only 31 of the 209 ASN prefixes contain a known exit. The 107 matching IPs are 0.18% of the ASN's addresses.
- Surfshark: 41 of 69 ASN prefixes contain a known exit. Known exits are 0.25% of the ASN's addresses.
- ProtonVPN exact-IP view: 473 in both, 694 only in gluetun, 186 only in the Go app.
- ProtonVPN IPv6 is a clear gap: gluetun has 580 addresses, the Go app has none.
- Neither source is complete. A union of both is better than either alone.
- NordVPN, Mullvad and PIA have not been compared yet.

## ASN audit of the Go app's VPN list

Live RIPEstat announced IPv4 counts, with the registry category from ipverse.

### Broad shared hosts (high false-positive risk)

| Label in Go app | ASN | Holder | Announced IPv4 |
|---|---|---|---|
| NordVPN | AS9009 | M247 Europe SRL | 1,630,720 addrs, 4,324 prefixes |
| NordVPN | AS212238 | CDNEXT Datacamp Limited | 1,188,096 |
| TunnelBear | AS21859 | Zenlayer Inc | 962,304 |
| iomart | AS20860 | iomart Cloud Services | 417,280 |
| NordVPN | AS272096, AS136787, AS207137, AS141039, AS147049 | PacketHub S.A. (five ASNs) | about 490,000 combined |
| NordVPN | AS137409 | GSL Networks Pty (ISP / transit, AU) | 171,008 |
| 3xktech | AS200373 | 3xK Tech GmbH | 56,320 |

### Wrong or doubtful

- AS44679 (labeled CyberGhost): BinBox Global Services / INVITE Systems SRL, a Romanian ISP
  (30 IPv4 prefixes, 10,240 addrs). Zero overlap with CyberGhost's 2,294 gluetun IPs.
  CyberGhost's exits are in 84 different /16s at hosting providers
  (largest: 173.239.0.0/16, 146.70.0.0/16, 95.181.0.0/16, 173.244.0.0/16).
- AS198571 (labeled 3xktech): announces no IPv4 at all, only 2 IPv6 prefixes. Holder is "PlainProxies".
- AS131199 (labeled NordVPN): Nexeon Technologies, 3,584 addrs. Link to Nord not established.

### Plausibly dedicated (holder name matches label)

| Label | ASN | Holder | Announced IPv4 |
|---|---|---|---|
| Mullvad | AS216025 | Mullvad VPN AB | 256 |
| Bullet Proof VPN | AS208765 | Bullet Proof VPN Ltd | 1,280 |
| VPNLand / VPNWholesaler | AS62635 | VPNWholesaler.com | 256 |
| Goose VPN | AS199700 | GOOSE B.V. | 256 |
| Unredacted | AS401401, AS401720 | Unredacted Inc | 512, 256 |
| Checkpoint / Perimeter 81 | AS398391 | Check Point Software | 11,776 |
| Tor | AS60729 | Torservers | 768 |
| Surfshark | AS209854 | Cyberzone S.A. | 94,464 |
| ExpressVPN | AS206092 | F.N.S. Holdings | 66,816 |

Unverified mappings: AS32751 (Octovpn, holder Nuclearfallout, 1,280 addrs), AS20448 (VPNtranet,
holder Peace Communications / Scipio Tech, 19,200 addrs).

### Why ASN space often isn't used by the VPN

1. The ASN belongs to someone else (the CyberGhost case).
2. The VPN's own ASN is mostly infrastructure: corporate, management, DNS, anycast, growth space.
3. The VPN rents servers at hosting providers, so exits live in other ASNs.
4. Server lists show only part of the picture.
5. Reserved or idle space exists, but it can't be told apart from the others without reverse DNS or traffic data.

## Candidate next steps

1. Decide on AS44679 (remove or relabel) and AS198571, AS131199.
2. Move the broad shared-host ASNs (AS9009, AS212238, AS21859, AS20860, PacketHub, AS137409) out of
   per-VPN labels. Either use the providers' server APIs instead, or put them under a separate
   "hosting" category.
3. Add a gluetun-style JSON parser to `update-vpn.go` and start with the 15 missing providers.
4. Add gluetun as a second source (union) for ExpressVPN, CyberGhost, Surfshark and ProtonVPN, including ProtonVPN IPv6.
5. Run the same gluetun comparison for NordVPN (does M247/Datacamp/PacketHub space actually contain Nord exits?), Mullvad and PIA.
6. Add a `category` field and per-provider metadata (source, timestamp), as the crawler does.
7. Add a delta guard so a bad upstream fetch can't overwrite a good list.
8. Check the crawler's unread code for other collection details, IPv6 handling and aggregation.

## Go app notes (`src/update-vpn.go`)

- Sources are listed in a `urls` map, with parallel `ids` and `labels` maps keyed by file name.
  The ASN IDs are fake values in the 65000 range used as internal identifiers (for example 65004 = NordVPN).
- ASN files are parsed with `readAsnJsonFileToStruct` (`src/http-stuff.go`); each prefix is added to the DB with `AppendToDb`.
- Commented-out ASNs: AS216059 (FREE VPN APP LIMITED, source stopped using IPs) and AS154050 (Gaming VPN, no longer listed).
