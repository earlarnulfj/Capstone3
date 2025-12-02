<?php
// Sidebar included after session already started

// --- Use namespaced admin session consistently ---
$isAdmin = (($_SESSION['admin']['role'] ?? null) === 'management');
$loginToken = $loginToken ?? getCurrentLoginToken();

function adminNavHref(string $path, ?string $loginToken): string {
    return htmlspecialchars(appendLoginTokenToUrl($path, $loginToken));
}

// --- (Optional) alert count ---
include_once '../config/database.php';
include_once '../models/alert_log.php';
include_once '../models/notification.php';
$database = new Database();
$db       = $database->getConnection();
$alert    = new AlertLog($db);
$notification = new Notification($db);

try {
    require_once __DIR__ . '/../ajax/calculate_active_stock_alerts.php';
    if (function_exists('calculateActiveStockAlerts')) {
        $unresolvedCount = (int)calculateActiveStockAlerts($db);
        $_SESSION['active_stock_alerts_count'] = $unresolvedCount;
    } else {
        $unresolvedCount = $alert->getUnresolvedAlerts()->rowCount();
    }
} catch (Throwable $t) {
    $unresolvedCount = $alert->getUnresolvedAlerts()->rowCount();
}

// Get unread notification count for admin users
$unreadNotificationCount = 0;
if ($isAdmin && isset($_SESSION['admin']['user_id'])) {
    $unreadNotificationCount = $notification->getUnreadCount('management', 1);
}

// For active state using current file name
$current = basename($_SERVER['PHP_SELF']);
?>

<nav id="sidebarMenu" class="col-md-3 col-lg-2 d-md-block bg-light sidebar collapse">
  <div class="position-sticky pt-3">
    <ul class="nav flex-column">

      <?php if ($isAdmin): ?>
        <li class="nav-item">
          <a class="nav-link <?= $current==='dashboard.php' ? 'active' : '' ?>" href="<?= adminNavHref('dashboard.php', $loginToken); ?>">
            <i class="bi bi-speedometer2 me-2"></i> Dashboard
          </a>
        </li>

        <li class="nav-item">
          <a class="nav-link <?= $current==='inventory.php' ? 'active' : '' ?>" href="<?= adminNavHref('inventory.php', $loginToken); ?>">
            <i class="bi bi-box-seam me-2"></i> Inventory
          </a>
        </li>

        <li class="nav-item">
          <a class="nav-link <?= $current==='suppliers.php' ? 'active' : '' ?>" href="<?= adminNavHref('suppliers.php', $loginToken); ?>">
            <i class="bi bi-truck me-2"></i> Suppliers
          </a>
        </li>

        <li class="nav-item">
          <a class="nav-link <?= $current==='orders.php' ? 'active' : '' ?>" href="<?= adminNavHref('orders.php', $loginToken); ?>">
            <i class="bi bi-cart-check me-2"></i> Orders
          </a>
        </li>

        <li class="nav-item">
          <a class="nav-link <?= $current==='sales.php' ? 'active' : '' ?>" href="<?= adminNavHref('sales.php', $loginToken); ?>">
            <i class="bi bi-cash-stack me-2"></i> Sales
          </a>
        </li>

        <li class="nav-item">
          <a class="nav-link <?= $current==='deliveries.php' ? 'active' : '' ?>" href="<?= adminNavHref('deliveries.php', $loginToken); ?>">
            <i class="bi bi-geo-alt me-2"></i> Deliveries
          </a>
        </li>

        <li class="nav-item">
          <a class="nav-link d-flex align-items-center <?= $current==='notifications.php' ? 'active' : '' ?>" href="<?= adminNavHref('notifications.php', $loginToken); ?>">
            <i class="bi bi-bell me-2" aria-hidden="true"></i> Notifications
            <?php if ($unreadNotificationCount > 0): ?>
              <span id="sidebar-notification-badge" class="badge bg-primary ms-1" role="status" aria-live="polite" aria-atomic="true" aria-label="Unread notifications: <?= (int)$unreadNotificationCount ?>"><?= (int)$unreadNotificationCount ?></span>
            <?php else: ?>
              <span id="sidebar-notification-badge" class="badge bg-primary ms-1" role="status" aria-live="polite" aria-atomic="true" aria-label="No unread notifications" style="display:none"></span>
            <?php endif; ?>
          </a>
        </li>

        <li class="nav-item">
          <a class="nav-link d-flex align-items-center <?= $current==='alerts.php' ? 'active' : '' ?>" href="<?= adminNavHref('alerts.php', $loginToken); ?>">
            <i class="bi bi-exclamation-triangle me-2"></i> Alerts
            <?php if ($unresolvedCount > 0): ?>
              <span class="badge bg-danger ms-1" id="sidebarAlertBadge"><?= (int)$unresolvedCount ?></span>
            <?php else: ?>
              <span class="badge bg-danger ms-1" id="sidebarAlertBadge" style="display: none;"></span>
            <?php endif; ?>
          </a>
        </li>

        <li class="nav-item">
          <a class="nav-link <?= $current==='reports.php' ? 'active' : '' ?>" href="<?= adminNavHref('reports.php', $loginToken); ?>">
            <i class="bi bi-file-earmark-text me-2"></i> Reports
          </a>
        </li>

        <li class="nav-item">
          <a class="nav-link <?= $current==='users.php' ? 'active' : '' ?>" href="<?= adminNavHref('users.php', $loginToken); ?>">
            <i class="bi bi-people me-2"></i> Users
          </a>
        </li>

        <li class="nav-item">
          <a class="nav-link <?= $current==='settings.php' ? 'active' : '' ?>" href="<?= adminNavHref('settings.php', $loginToken); ?>">
            <i class="bi bi-gear me-2"></i> Settings
          </a>
        </li>
        <li class="nav-item">
          <a class="nav-link <?= $current==='profile.php' ? 'active' : '' ?>" href="<?= adminNavHref('profile.php', $loginToken); ?>">
            <i class="bi bi-person me-2"></i> Profile
          </a>
        </li>
      <?php endif; ?>
    </ul>

    <h6 class="sidebar-heading d-flex justify-content-between align-items-center px-3 mt-4 mb-1 text-muted">
      <span>System</span>
    </h6>
    <ul class="nav flex-column mb-2">
      <?php if ($isAdmin): ?>
        <li class="nav-item">
          <a class="nav-link <?= $current==='admin_pos.php' ? 'active' : '' ?>" href="<?= adminNavHref('admin_pos.php', $loginToken); ?>">
            <i class="bi bi-calculator me-2"></i> POS System (Admin)
          </a>
        </li>
      <?php endif; ?>
      <li class="nav-item">
        <?php
        $logoutUrl = '../logout.php?role=admin';
        if ($loginToken) {
            $logoutUrl = appendLoginTokenToUrl($logoutUrl, $loginToken, 'token');
        }
        ?>
        <a class="nav-link" href="<?= htmlspecialchars($logoutUrl); ?>" data-logout-link="1">
          <i class="bi bi-box-arrow-right me-2"></i> Logout
        </a>
      </li>
    </ul>
  </div>
</nav>
<script>
  (function(){
    if (window.alertBadgeManager) return;
    var lastCount = null;
    function parseCount(r){
      var c = 0;
      try { c = parseInt((r && r.active_stock_alerts),10) || 0; } catch(e){ c = 0; }
      return c;
    }
    function updateBadge(c){
      var el = document.getElementById('sidebarAlertBadge');
      var link = document.querySelector('a[href="alerts.php"]');
      if (c>0){
        if (!el && link){
          el = document.createElement('span');
          el.id = 'sidebarAlertBadge';
          el.className = 'badge bg-danger ms-1';
          el.textContent = c;
          link.appendChild(el);
        } else if (el){
          el.textContent = c;
          el.style.display = 'inline';
        }
      } else if (el){
        el.style.display = 'none';
      }
    }
    function fetchCounts(){
      fetch('ajax/get_alert_counts.php', { method: 'GET', credentials: 'same-origin' })
        .then(function(res){ return res.ok ? res.json() : Promise.reject(new Error('bad_status_'+res.status)); })
        .then(function(r){
          if (r && r.success){
            var c = parseCount(r);
            if (lastCount === null || lastCount !== c){
              lastCount = c;
            }
            updateBadge(c);
          }
        })
        .catch(function(err){ try { console.warn('alert_badge_update_failed', err && err.message ? err.message : err); } catch(e){} });
    }
    function monitorInventory(){
      fetch('ajax/inventory_change_feed.php', { method: 'GET', credentials: 'same-origin' })
        .then(function(res){ return res.ok ? res.json() : Promise.reject(new Error('bad_status_'+res.status)); })
        .then(function(r){ if (r && r.changed) { fetchCounts(); } })
        .catch(function(){ });
    }
    fetchCounts();
    var pollId = setInterval(fetchCounts, 20000);
    var invId = setInterval(monitorInventory, 10000);
    document.addEventListener('visibilitychange', function(){ if (!document.hidden) fetchCounts(); });
    window.addEventListener('focus', function(){ fetchCounts(); });
    window.alertBadgeManager = { stop:function(){ try{ clearInterval(pollId); clearInterval(invId);}catch(e){} } };
  })();
</script>
