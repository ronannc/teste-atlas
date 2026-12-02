<?php

namespace App\Enums;

enum NotificationType: string
{
    case TicketIssued = 'ticket_issued';
    case PurchaseCancelled = 'purchase_cancelled';
}
