<?php

// Modified by GIA Consulting: GIA RD remote management, Wake-on-LAN relays.

namespace App\Services\Mgmt;

use App\Models\Device;
use App\Models\MgmtDeviceToken;
use App\Models\MgmtTelemetryLatest;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * The console cannot send a magic packet onto a client's LAN, so wol.send is
 * a job for another enrolled, online device on the target's network: one with
 * an IPv4 address in the same /24 (directed broadcast x.y.z.255), or else one
 * behind the same public IP (limited broadcast, the agent's default).
 */
final class WakeOnLan
{
    /** @return array<int,string> */
    public static function macsOf(Device $device): array
    {
        $t = MgmtTelemetryLatest::where('device_id', $device->id)->first();
        $macs = [];
        foreach ((array) ($t?->data['nics'] ?? []) as $nic) {
            $mac = strtolower(str_replace('-', ':', (string) ($nic['mac'] ?? '')));
            if (preg_match(Actions::MAC_RE, $mac) && $mac !== '00:00:00:00:00:00') {
                $macs[] = $mac;
            }
        }

        return array_slice(array_values(array_unique($macs)), 0, 32);
    }

    /** @return array<int,string> private IPv4 /24 prefixes ("192.168.0") */
    public static function prefixesOf(?MgmtTelemetryLatest $t): array
    {
        $out = [];
        foreach ((array) ($t?->data['nics'] ?? []) as $nic) {
            foreach ((array) ($nic['ipv4'] ?? []) as $ip) {
                $ip = explode('/', (string) $ip)[0];
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) && ! str_starts_with($ip, '127.') && ! str_starts_with($ip, '169.254.')) {
                    $out[] = implode('.', array_slice(explode('.', $ip), 0, 3));
                }
            }
        }

        return array_values(array_unique($out));
    }

    /**
     * @return Collection<int,array{device:Device,broadcast:?string,why:string}>
     */
    public static function relaysFor(Device $target, User $user): Collection
    {
        $tt = MgmtTelemetryLatest::where('device_id', $target->id)->first();
        $targetPrefixes = self::prefixesOf($tt);
        $targetPublic = $tt?->public_ip ?: $target->last_online_ip;

        $enrolled = MgmtDeviceToken::active()->pluck('device_id')->all();
        $candidates = Device::query()->visibleTo($user)->online()
            ->whereKeyNot($target->id)->whereIn('id', $enrolled ?: [0])->get();
        $tel = MgmtTelemetryLatest::whereIn('device_id', $candidates->pluck('id'))->get()->keyBy('device_id');

        return $candidates->map(function (Device $d) use ($tel, $targetPrefixes, $targetPublic) {
            $t = $tel->get($d->id);
            $shared = array_values(array_intersect(self::prefixesOf($t), $targetPrefixes));
            if ($shared !== []) {
                return ['device' => $d, 'broadcast' => $shared[0].'.255', 'why' => $shared[0].'.0/24'];
            }
            $public = $t?->public_ip ?: $d->last_online_ip;
            if ($targetPublic && $public && $public === $targetPublic) {
                return ['device' => $d, 'broadcast' => null, 'why' => 'public IP '.$public];
            }

            return null;
        })->filter()->sortBy(fn ($r) => $r['broadcast'] === null ? 1 : 0)->values();
    }
}
