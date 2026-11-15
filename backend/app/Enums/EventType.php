<?php

namespace App\Enums;

use App\Enums\Concerns\HasValues;

enum EventType: string
{
    use HasValues;

    case TableSeated = 'table.seated';
    case TableWaitExceeded = 'table.wait_exceeded';
    case TableServiceStarted = 'table.service_started';
    case TableGuestsLeft = 'table.guests_left';
    case TableCleaningStarted = 'table.cleaning_started';
    case TableCleaned = 'table.cleaned';
    case TableStatusManual = 'table.status_manual';
    case TableUnknown = 'table.unknown';
    case TableRecovered = 'table.recovered';
    case TableLongStay = 'table.long_stay';
    case DeviceOnline = 'device.online';
    case DeviceOffline = 'device.offline';
    case CameraOnline = 'camera.online';
    case CameraOffline = 'camera.offline';
    case NotificationAck = 'notification.ack';
}
