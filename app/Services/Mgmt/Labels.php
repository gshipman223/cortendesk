<?php

// Modified by GIA Consulting: GIA RD remote management, translated labels.

namespace App\Services\Mgmt;

/**
 * Labels for values the console shows (actions, states, alert types...).
 * Every key is written out literally so `php artisan lang:check` sees it
 * used; an unknown value falls back to the raw value, escaped by Blade.
 */
final class Labels
{
    public static function action(?string $v): string
    {
        return match ((string) $v) {
            'agent.ping' => __('mgmt.action_agent_ping'),
            'status.refresh' => __('mgmt.action_status_refresh'),
            'power.restart' => __('mgmt.action_power_restart'),
            'power.shutdown' => __('mgmt.action_power_shutdown'),
            'session.lock' => __('mgmt.action_session_lock'),
            'session.logoff' => __('mgmt.action_session_logoff'),
            'user.message' => __('mgmt.action_user_message'),
            'wol.send' => __('mgmt.action_wol_send'),
            'agent.pause' => __('mgmt.action_agent_pause'),
            'logs.query' => __('mgmt.action_logs_query'),
            'proc.list' => __('mgmt.action_proc_list'),
            'proc.kill' => __('mgmt.action_proc_kill'),
            'svc.list' => __('mgmt.action_svc_list'),
            'svc.control' => __('mgmt.action_svc_control'),
            'software.list' => __('mgmt.action_software_list'),
            'net.info' => __('mgmt.action_net_info'),
            'script.run' => __('mgmt.action_script_run'),
            'file.push' => __('mgmt.action_file_push'),
            'file.pull' => __('mgmt.action_file_pull'),
            'software.install' => __('mgmt.action_software_install'),
            'software.uninstall' => __('mgmt.action_software_uninstall'),
            'pkgmgr.install' => __('mgmt.action_pkgmgr_install'),
            'pkgmgr.uninstall' => __('mgmt.action_pkgmgr_uninstall'),
            default => (string) $v,
        };
    }

    public static function state(?string $v): string
    {
        return match ((string) $v) {
            'queued' => __('mgmt.state_queued'),
            'sent' => __('mgmt.state_sent'),
            'received' => __('mgmt.state_received'),
            'running' => __('mgmt.state_running'),
            'downloading' => __('mgmt.state_downloading'),
            'verifying' => __('mgmt.state_verifying'),
            'installing' => __('mgmt.state_installing'),
            'succeeded' => __('mgmt.state_succeeded'),
            'failed' => __('mgmt.state_failed'),
            'timed_out' => __('mgmt.state_timed_out'),
            'rejected' => __('mgmt.state_rejected'),
            'reboot_required' => __('mgmt.state_reboot_required'),
            'expired' => __('mgmt.state_expired'),
            'cancelled' => __('mgmt.state_cancelled'),
            default => (string) $v,
        };
    }

    public static function alertType(?string $v): string
    {
        return match ((string) $v) {
            'offline' => __('mgmt.alert_type_offline'),
            'disk_low' => __('mgmt.alert_type_disk_low'),
            'job_failed' => __('mgmt.alert_type_job_failed'),
            'device_enrolled' => __('mgmt.alert_type_device_enrolled'),
            'admin_action' => __('mgmt.alert_type_admin_action'),
            'cpu_high' => __('mgmt.alert_type_cpu_high'),
            'mem_high' => __('mgmt.alert_type_mem_high'),
            'reboot_required' => __('mgmt.alert_type_reboot_required'),
            'service_stopped' => __('mgmt.alert_type_service_stopped'),
            'event_log_match' => __('mgmt.alert_type_event_log_match'),
            default => (string) $v,
        };
    }

    public static function canary(?string $v): string
    {
        return match ((string) $v) {
            'hint' => __('mgmt.canary_hint'),
            'pending' => __('mgmt.canary_pending'),
            'passed' => __('mgmt.canary_passed'),
            'failed' => __('mgmt.canary_failed'),
            default => (string) $v,
        };
    }

    public static function freq(?string $v): string
    {
        return match ((string) $v) {
            'once' => __('mgmt.freq_once'),
            'daily' => __('mgmt.freq_daily'),
            'weekly' => __('mgmt.freq_weekly'),
            default => (string) $v,
        };
    }

    public static function resource(?string $v): string
    {
        return match ((string) $v) {
            'manage' => __('mgmt.resource_manage'),
            'scripts' => __('mgmt.resource_scripts'),
            'software' => __('mgmt.resource_software'),
            default => (string) $v,
        };
    }

    public static function level(?string $v): string
    {
        return match ((string) $v) {
            'none' => __('mgmt.level_none'),
            'viewer' => __('mgmt.level_viewer'),
            'operator' => __('mgmt.level_operator'),
            'admin' => __('mgmt.level_admin'),
            default => (string) $v,
        };
    }

    public static function svc(?string $v): string
    {
        return match ((string) $v) {
            'start' => __('mgmt.svc_start'),
            'stop' => __('mgmt.svc_stop'),
            'restart' => __('mgmt.svc_restart'),
            'confirm' => __('mgmt.svc_confirm'),
            default => (string) $v,
        };
    }

    public static function modal(?string $v): string
    {
        return match ((string) $v) {
            'power.restart' => __('mgmt.modal_power_restart'),
            'power.shutdown' => __('mgmt.modal_power_shutdown'),
            'session.logoff' => __('mgmt.modal_session_logoff'),
            'user.message' => __('mgmt.modal_user_message'),
            'wol.send' => __('mgmt.modal_wol_send'),
            'reset' => __('mgmt.modal_reset'),
            'pause' => __('mgmt.modal_pause'),
            default => (string) $v,
        };
    }

    public static function nav(?string $v): string
    {
        return match ((string) $v) {
            'jobs' => __('mgmt.nav_jobs'),
            'packages' => __('mgmt.nav_packages'),
            'scripts' => __('mgmt.nav_scripts'),
            'alerts' => __('mgmt.nav_alerts'),
            'settings' => __('mgmt.nav_settings'),
            default => (string) $v,
        };
    }
}
