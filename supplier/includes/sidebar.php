<?php
$loginToken = $loginToken ?? getCurrentLoginToken();
// Get supplier info for sidebar
$supplier_id = $_SESSION['user_id'] ?? 0;
$supplier_name = $_SESSION['username'] ?? 'Supplier';

// Count pending orders for badge (with error handling)
$pending_orders = 0;
try {
    if (isset($pdo)) {
        $stmt = $pdo->prepare("SELECT COUNT(*) FROM orders WHERE supplier_id = ? AND confirmation_status = 'pending'");
        $stmt->execute([$supplier_id]);
        $pending_orders = $stmt->fetchColumn();
    }
} catch (Exception $e) {
    // Handle error silently for now
    $pending_orders = 0;
}

// Get current page for active navigation
$current_page = basename($_SERVER['PHP_SELF']);
?>
<!-- Sidebar -->
<nav id="sidebarMenu" class="col-md-3 col-lg-2 d-md-block bg-light sidebar collapse">
    <div class="position-sticky pt-4">
        <div class="text-center mb-4 p-3">
            <div class="sidebar-logo">
                <i class="bi bi-truck"></i>
            </div>
            <h5 class="text-dark mt-3 mb-1">Supplier Portal</h5>
            <div class="supplier-info">
                <small class="text-muted"><?php echo htmlspecialchars($_SESSION['username'] ?? 'Supplier'); ?></small>
                <div class="status-indicator">
                    <span class="status-dot"></span>
                    <small class="text-muted">Online</small>
                </div>
            </div>
        </div>
        
        <ul class="nav flex-column">
            <li class="nav-item">
                <a class="nav-link <?php echo ($current_page == 'dashboard.php') ? 'active' : ''; ?>" href="<?php echo htmlspecialchars(appendLoginTokenToUrl('dashboard.php', $loginToken)); ?>">
                    <i class="bi bi-speedometer2 me-2"></i>Dashboard
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo ($current_page == 'orders.php') ? 'active' : ''; ?>" href="<?php echo htmlspecialchars(appendLoginTokenToUrl('orders.php', $loginToken)); ?>">
                    <i class="bi bi-box-seam me-2"></i>Orders
                    <span id="orders-badge" class="badge bg-warning text-dark ms-auto" data-server-count="<?php echo (int)$pending_orders; ?>" style="<?php echo ($pending_orders > 0) ? 'display:inline;' : 'display:none;'; ?>"><?php echo (int)$pending_orders; ?></span>
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo ($current_page == 'products.php') ? 'active' : ''; ?>" href="<?php echo htmlspecialchars(appendLoginTokenToUrl('products.php', $loginToken)); ?>">
                    <i class="bi bi-grid me-2"></i>My Products
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo ($current_page == 'deliveries.php') ? 'active' : ''; ?>" href="<?php echo htmlspecialchars(appendLoginTokenToUrl('deliveries.php', $loginToken)); ?>">
                    <i class="bi bi-truck me-2"></i>Deliveries
                </a>
            </li>
            <?php
            $unread_notifications = 0;
            try {
                if (isset($pdo)) {
                    $stmt = $pdo->prepare("SELECT COUNT(*) FROM notifications WHERE recipient_type = 'supplier' AND recipient_id = ? AND (is_read = 0 OR is_read IS NULL) AND (status IS NULL OR status != 'read')");
                    $stmt->execute([$supplier_id]);
                    $unread_notifications = (int)$stmt->fetchColumn();
                }
            } catch (Exception $e) { $unread_notifications = 0; }
            ?>
            <li class="nav-item">
                <a class="nav-link <?php echo ($current_page == 'notifications.php') ? 'active' : ''; ?>" href="<?php echo htmlspecialchars(appendLoginTokenToUrl('notifications.php', $loginToken)); ?>" aria-label="Notifications">
                    <i class="bi bi-bell me-2" aria-hidden="true"></i>Notifications
                    <span id="sidebar-notification-badge" class="badge rounded-pill bg-danger ms-auto" role="status" aria-live="polite" aria-atomic="true" data-server-count="<?php echo (int)$unread_notifications; ?>" style="<?php echo ($unread_notifications > 0) ? 'display:inline;' : 'display:none;'; ?>"><?php echo (int)$unread_notifications; ?></span>
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo ($current_page == 'chat.php') ? 'active' : ''; ?>" href="<?php echo htmlspecialchars(appendLoginTokenToUrl('chat.php', $loginToken)); ?>">
                    <i class="bi bi-chat-dots me-2"></i>Chat
                    <span id="unread-count" class="badge bg-danger ms-auto" style="display: none;"></span>
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link <?php echo ($current_page == 'profile.php') ? 'active' : ''; ?>" href="<?php echo htmlspecialchars(appendLoginTokenToUrl('profile.php', $loginToken)); ?>">
                    <i class="bi bi-person me-2"></i>Profile
                </a>
            </li>
            <li class="nav-item mt-3">
                <?php
                $logoutUrl = '../logout.php?role=supplier';
                if ($loginToken) {
                    $logoutUrl = appendLoginTokenToUrl($logoutUrl, $loginToken, 'token');
                }
                ?>
                <a class="nav-link text-warning" href="<?php echo htmlspecialchars($logoutUrl); ?>" data-logout-link="1">
                    <i class="bi bi-box-arrow-right me-2"></i>Logout
                </a>
            </li>
        </ul>
    </div>
</nav>

<style>
.sidebar {
    min-height: 100vh;
    background-color: #ffffff;
    color: #212529;
    box-shadow: 2px 0 10px rgba(0, 0, 0, 0.05);
    border-right: 1px solid rgba(0, 0, 0, 0.08);
}

.sidebar-logo {
    width: 60px;
    height: 60px;
    background: linear-gradient(135deg, #3b82f6, #1d4ed8);
    border-radius: 15px;
    display: flex;
    align-items: center;
    justify-content: center;
    margin: 0 auto;
    box-shadow: 0 4px 15px rgba(59, 130, 246, 0.3);
}

.sidebar-logo i {
    font-size: 1.5rem;
    color: white;
}

.supplier-info {
    margin-top: 0.5rem;
}

.status-indicator {
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 0.5rem;
    margin-top: 0.25rem;
}

.status-dot {
    width: 8px;
    height: 8px;
    background: #10b981;
    border-radius: 50%;
    animation: pulse 2s infinite;
}

@keyframes pulse {
    0% { opacity: 1; }
    50% { opacity: 0.5; }
    100% { opacity: 1; }
}

.nav-link {
    color: rgba(33, 37, 41, 0.8);
    transition: all 0.3s ease;
    margin: 3px 12px;
    border-radius: 12px;
    padding: 12px 16px;
    position: relative;
    overflow: hidden;
}

.nav-link::before {
    content: '';
    position: absolute;
    top: 0;
    left: -100%;
    width: 100%;
    height: 100%;
    background: linear-gradient(90deg, transparent, rgba(0,0,0,0.06), transparent);
    transition: left 0.5s;
}

.nav-link:hover::before {
    left: 100%;
}

.nav-link:hover, .nav-link.active {
    color: #212529;
    background: rgba(0, 0, 0, 0.05);
    box-shadow: 0 2px 8px rgba(0,0,0,0.08);
}
.nav-link i {
    width: 20px;
    text-align: center;
}
.badge {
    font-size: 0.7rem;
}
.badge.rounded-pill {
    transition: opacity 0.25s ease, transform 0.25s ease;
}
.badge.rounded-pill[style*="display:inline"] {
    opacity: 1;
    transform: scale(1);
}
.badge.rounded-pill[style*="display:none"] {
    opacity: 0;
    transform: scale(0.9);
}
@media (max-width: 768px) {
    #notif-badge { font-size: 0.65rem; }
}
</style>

<script>
// Define supplier ID globally for chat functionality
var supplierId = <?php echo (int)$supplier_id; ?>;

// Check for unread messages periodically
function checkUnreadMessages() {
    if (supplierId > 0) {
        fetch('../admin/api/chat_messages.php?supplier_id=' + supplierId + '&count_only=true')
            .then(function(response) { return response.json(); })
            .then(function(data) {
                var badge = document.getElementById('unread-count');
                if (badge) {
                    if (data.success && data.unread_count > 0) {
                        badge.textContent = data.unread_count;
                        badge.style.display = 'inline';
                    } else {
                        badge.style.display = 'none';
                    }
                }
            })
            .catch(function(error) {
                console.error('Error checking unread messages:', error);
            });
    }
}

// Check for unread messages every 30 seconds
if (supplierId > 0) {
    setInterval(checkUnreadMessages, 30000);
    // Check immediately on page load
    setTimeout(checkUnreadMessages, 1000);
}

// Orders badge state management
(function() {
    try {
        var badgeEl = document.getElementById('orders-badge');
        if (!badgeEl) {
            return;
        }

        var serverCountAttr = badgeEl.getAttribute('data-server-count');
        var serverCount = serverCountAttr !== null ? parseInt(serverCountAttr, 10) : null;
        if (isNaN(serverCount)) { serverCount = null; }

        var stored = null;
        try {
            stored = JSON.parse(localStorage.getItem('supplierOrdersBadgeState') || 'null');
        } catch (e) {
            stored = null;
        }

        var finalCount = serverCount !== null ? serverCount : (stored && typeof stored.count === 'number' ? stored.count : 0);
        if (typeof finalCount !== 'number' || isNaN(finalCount)) { finalCount = 0; }

        // Apply final state
        badgeEl.textContent = String(finalCount);
        if (finalCount > 0) {
            badgeEl.style.display = 'inline';
        } else {
            badgeEl.style.display = 'none';
        }

        // Persist
        var toStore = { count: finalCount, visible: finalCount > 0, ts: Date.now() };
        localStorage.setItem('supplierOrdersBadgeState', JSON.stringify(toStore));
    } catch (err) {
        console.error('[OrdersBadge] Error during state management:', err);
    }
})();

(function() {
    try {
        var nb = document.getElementById('sidebar-notification-badge');
        if (!nb) return;
        var serverAttr = nb.getAttribute('data-server-count');
        var serverVal = serverAttr !== null ? parseInt(serverAttr, 10) : null;
        if (isNaN(serverVal)) serverVal = null;
        var stored;
        try { stored = JSON.parse(localStorage.getItem('supplierNotificationBadgeState') || 'null'); } catch(e) { stored = null; }
        var initial = serverVal !== null ? serverVal : (stored && typeof stored.count === 'number' ? stored.count : 0);
        if (typeof initial !== 'number' || isNaN(initial)) initial = 0;
        nb.textContent = String(initial);
        nb.style.display = initial > 0 ? 'inline' : 'none';
        localStorage.setItem('supplierNotificationBadgeState', JSON.stringify({ count: initial, visible: initial > 0, ts: Date.now() }));
        // Avoid duplicate polling if global manager exists
        if (window.notificationBadgeManager) {
            return;
        }
        var isRefreshing = false;
        function refresh() {
            if (isRefreshing) return;
            isRefreshing = true;
            fetch('ajax/get_notification_count.php', { cache: 'no-store' })
                .then(function(r){ return r.json(); })
                .then(function(data){
                    var c = parseInt((data && data.count) || 0, 10);
                    if (isNaN(c)) c = 0;
                    nb.textContent = String(c);
                    nb.style.display = c > 0 ? 'inline' : 'none';
                    localStorage.setItem('supplierNotificationBadgeState', JSON.stringify({ count: c, visible: c > 0, ts: Date.now() }));
                })
                .catch(function(){ /* silent */ })
                .finally(function(){ isRefreshing = false; });
        }
        setInterval(refresh, 15000);
        setTimeout(refresh, 1000);
    } catch(e) {}
})();
</script>