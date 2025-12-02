<?php
$loginToken = $loginToken ?? getCurrentLoginToken();
$currentPage = basename($_SERVER['PHP_SELF']);
function staffNavLink(string $path, string $currentPage, ?string $loginToken): string {
    $active = $currentPage === $path ? 'active' : '';
    $href = htmlspecialchars(appendLoginTokenToUrl($path, $loginToken));
    return sprintf('class="nav-link %s" href="%s"', $active, $href);
}
$logoutUrl = '../logout.php?role=staff';
if ($loginToken) {
    $logoutUrl = appendLoginTokenToUrl($logoutUrl, $loginToken, 'token');
}
?>
<nav id="sidebarMenu" class="col-md-3 col-lg-2 d-md-block bg-light sidebar collapse">
    <div class="position-sticky pt-3">
        <ul class="nav flex-column">
            <li class="nav-item">
                <a <?php echo staffNavLink('pos.php', $currentPage, $loginToken); ?>>
                    <i class="bi bi-calculator me-2"></i>
                    Point of Sale
                </a>
            </li>
            <li class="nav-item">
                <a <?php echo staffNavLink('inventory.php', $currentPage, $loginToken); ?>>
                    <i class="bi bi-box-seam me-2"></i>
                    View Inventory
                </a>
            </li>
            <li class="nav-item">
                <a <?php echo staffNavLink('sales_history.php', $currentPage, $loginToken); ?>>
                    <i class="bi bi-clock-history me-2"></i>
                    Sales History
                </a>
            </li>
            <li class="nav-item">
                <a <?php echo staffNavLink('profile.php', $currentPage, $loginToken); ?>>
                    <i class="bi bi-person me-2"></i>
                    My Profile
                </a>
            </li>
        </ul>
        
        <h6 class="sidebar-heading d-flex justify-content-between align-items-center px-3 mt-4 mb-1 text-muted">
            <span>System</span>
        </h6>
        <ul class="nav flex-column mb-2">
            <li class="nav-item">
                <a class="nav-link" href="<?php echo htmlspecialchars($logoutUrl); ?>" id="logoutLink" data-logout-link="1">
                    <i class="bi bi-box-arrow-right me-2"></i>
                    Logout
                </a>
            </li>
        </ul>
    </div>
</nav>
