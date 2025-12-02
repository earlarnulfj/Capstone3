<?php
$loginToken = $loginToken ?? getCurrentLoginToken();
$homeHref = htmlspecialchars(appendLoginTokenToUrl('dashboard.php', $loginToken));
?>
<header class="navbar navbar-dark sticky-top bg-dark flex-md-nowrap p-0 shadow">
    <a class="navbar-brand col-md-3 col-lg-2 me-0 px-3" href="<?php echo $homeHref; ?>">Inventory System</a>
    <button class="navbar-toggler position-absolute d-md-none collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#sidebarMenu" aria-controls="sidebarMenu" aria-expanded="false" aria-label="Toggle navigation">
        <span class="navbar-toggler-icon"></span>
    </button>
</header>
<script>
window.__adminLoginToken = <?php echo json_encode($loginToken); ?>;
</script>
<script src="assets/js/login-token.js"></script>
<script src="assets/js/notification-badge.js"></script>
