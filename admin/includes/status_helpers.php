<?php
const ORDER_STATUS_LABELS = [
    'pending' => 'Pending',
    'confirmed' => 'Confirmed',
    'delivered' => 'Delivered',
    'completed' => 'Completed',
    'cancelled' => 'Cancelled'
];
const ORDER_STATUS_BADGES = [
    'pending' => 'bg-warning',
    'confirmed' => 'bg-success',
    'delivered' => 'bg-primary',
    'completed' => 'bg-info',
    'cancelled' => 'bg-danger'
];
function renderOrderStatusBadge(?string $status): string {
    $s = strtolower((string)$status);
    $label = ORDER_STATUS_LABELS[$s] ?? ucfirst($s);
    $cls = ORDER_STATUS_BADGES[$s] ?? 'bg-secondary';
    return '<span class="badge ' . $cls . '">' . htmlspecialchars($label) . '</span>';
}