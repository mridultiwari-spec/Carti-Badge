<?php
require_once __DIR__ . '/config/db.php';
require_once __DIR__ . '/app_config.php';
require_once __DIR__ . '/config/session_auth_token.php';
require_once __DIR__ . '/update_metafield.php';

$customLog = __DIR__ . '/app_debug.log';

function debugLog($message)
{
    global $customLog;
    $timestamp = date('Y-m-d H:i:s');
    file_put_contents($customLog, "[{$timestamp}] {$message}\n", FILE_APPEND);
}

debugLog("=== SCRIPT STARTED ===");
debugLog("Request URI: " . ($_SERVER['REQUEST_URI'] ?? 'unknown'));
debugLog("Request Method: " . ($_SERVER['REQUEST_METHOD'] ?? 'unknown'));

function redirectToInstall($shop, $api_key, $app_url)
{
    if (!$shop) {
        die("Shop parameter required");
    }

    $state = bin2hex(openssl_random_pseudo_bytes(16));
    $_SESSION['shopify_state'] = $state;
    $_SESSION['shop'] = $shop;

    $scopes = 'write_products,read_products,read_online_store_pages,write_online_store_pages';
    $redirectUri = $app_url . '/install.php';

    $installUrl = 'https://' . $shop . '/admin/oauth/authorize?' . http_build_query(array(
        'client_id' => $api_key,
        'scope' => $scopes,
        'redirect_uri' => $redirectUri,
        'state' => $state,
        'grant_options[]' => 'per-user'
    ));

    header("Location: " . $installUrl);
    exit;
}

function fetchShopifyProducts($accessToken, $shop)
{
    $allProducts = array();
    $hasNextPage = true;
    $cursor = null;
    $productsPerPage = 250;
    $pageCount = 0;

    while ($hasNextPage) {
        $pageCount++;
        $cursorParam = $cursor ? ', after: "' . $cursor . '"' : '';
        $query = '{
            products(first: ' . $productsPerPage . $cursorParam . ', sortKey: TITLE) {
                edges {
                    node {
                        id
                        title
                        vendor
                        status
                        images(first: 1) {
                            edges {
                                node {
                                    url
                                }
                            }
                        }
                        variants(first: 1) {
                            edges {
                                node {
                                    price
                                }
                            }
                        }
                    }
                    cursor
                }
                pageInfo {
                    hasNextPage
                    endCursor
                }
            }
        }';

        $url = 'https://' . $shop . '/admin/api/2024-10/graphql.json';
        $postFields = json_encode(array('query' => $query));

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $postFields);
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'Content-Type: application/json',
            'X-Shopify-Access-Token: ' . $accessToken
        ));
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        debugLog("GraphQL HTTP Code: " . $httpCode);
        debugLog("GraphQL Response: " . $response);

        if ($httpCode != 200) {
            return array('success' => false, 'error' => 'Failed to fetch products');
        }

        $result = json_decode($response, true);
        if (!isset($result['data']['products']['edges'])) {
            return array('success' => false, 'error' => 'No products found');
        }

        foreach ($result['data']['products']['edges'] as $edge) {
            $node = $edge['node'];
            preg_match('/gid:\/\/shopify\/Product\/(\d+)/', $node['id'], $matches);
            $productId = isset($matches[1]) ? $matches[1] : $node['id'];

            $allProducts[] = array(
                'id' => $productId,
                'gid' => $node['id'],
                'title' => $node['title'],
                'vendor' => $node['vendor'],
                'status' => $node['status'],
                'image' => isset($node['images']['edges'][0]['node']['url']) ? $node['images']['edges'][0]['node']['url'] : null,
                'price' => isset($node['variants']['edges'][0]['node']['price']) ? $node['variants']['edges'][0]['node']['price'] : '0.00'
            );
        }

        $pageInfo = $result['data']['products']['pageInfo'];
        $hasNextPage = $pageInfo['hasNextPage'];
        $cursor = $pageInfo['endCursor'];

        if (count($allProducts) > 25000) {
            break;
        }
    }

    return array('success' => true, 'products' => $allProducts);
}

function getShopBanners($pdo, $bannerTable, $shop)
{
    $stmt = $pdo->prepare("SELECT * FROM `$bannerTable` WHERE shop = :shop ORDER BY created_at DESC");
    $stmt->execute(array(':shop' => $shop));
    return $stmt->fetchAll(PDO::FETCH_ASSOC);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_SERVER['CONTENT_TYPE']) && strpos($_SERVER['CONTENT_TYPE'], 'application/json') !== false) {
    header('Content-Type: application/json');
    debugLog("=== POST REQUEST RECEIVED ===");
    debugLog("POST Body: " . file_get_contents('php://input'));
    try {
        $input = json_decode(file_get_contents('php://input'), true);

        if (!$input) {
            echo json_encode(array('success' => false, 'message' => 'Invalid input data'));
            exit;
        }

        $bannerName = trim((string) ($input['banner_name'] ?? ''));
        $productIds = $input['product_ids'] ?? array();
        $bannerContent = (string) ($input['banner_content'] ?? '');
        $shopParam = (string) ($input['shop'] ?? '');
        $bannerId = isset($input['banner_id']) ? (int) $input['banner_id'] : null;

        if (empty($bannerName) || empty($productIds) || empty($bannerContent)) {
            echo json_encode(array('success' => false, 'message' => 'Missing required fields'));
            exit;
        }

        if (empty($shopParam)) {
            echo json_encode(array('success' => false, 'message' => 'Shop parameter missing'));
            exit;
        }

        $pdo = getDatabaseConnection();

        $bannerTable = (isset($app_prefix) && !empty($app_prefix)) ? $app_prefix . 'product_banners' : 'product_banners';

        $createTableSQL = "CREATE TABLE IF NOT EXISTS `$bannerTable`(
            `id` INT(11) NOT NULL AUTO_INCREMENT,
            `shop` VARCHAR(255) NOT NULL,
            `banner_name` VARCHAR(255) NOT NULL,
            `product_ids` TEXT NOT NULL,
            `banner_content` TEXT NOT NULL,
            `status` VARCHAR(50) DEFAULT 'active',
            `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (`id`),
            KEY `idx_shop` (`shop`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

        $pdo->exec($createTableSQL);

        $productIdsJson = json_encode($productIds);

        if ($bannerId) {
            $stmt = $pdo->prepare("UPDATE `$bannerTable` SET banner_name = :name, product_ids = :products, banner_content = :content WHERE id = :id AND shop = :shop");
            $stmt->execute(array(
                ':name' => $bannerName,
                ':products' => $productIdsJson,
                ':content' => $bannerContent,
                ':id' => $bannerId,
                ':shop' => $shopParam
            ));

            debugLog("Syncing to metafield for shop: $shopParam");
            $syncResult = syncBannerToMetafield($shopParam, $bannerContent, $productIds);
            debugLog("Sync result: " . json_encode($syncResult));

            echo json_encode(array('success' => true, 'message' => 'Banner updated successfully', 'banner_id' => $bannerId));
        } else {
            $stmt = $pdo->prepare("INSERT INTO `$bannerTable` (shop, banner_name, product_ids, banner_content) VALUES (:shop, :name, :products, :content)");
            $stmt->execute(array(
                ':shop' => $shopParam,
                ':name' => $bannerName,
                ':products' => $productIdsJson,
                ':content' => $bannerContent
            ));
            $newBannerId = $pdo->lastInsertId();

            debugLog("Syncing to metafield for shop: $shopParam");
            $syncResult = syncBannerToMetafield($shopParam, $bannerContent, $productIds);
            debugLog("Sync result: " . json_encode($syncResult));

            echo json_encode(array('success' => true, 'message' => 'Banner saved successfully', 'banner_id' => $newBannerId));
        }

    } catch (Exception $e) {
        error_log("Save error: " . $e->getMessage());
        echo json_encode(array('success' => false, 'message' => 'Database error: ' . $e->getMessage()));
    }
    exit;
}

if (isset($_GET['ajax']) && $_GET['ajax'] == '1' && isset($_GET['action']) && $_GET['action'] == 'fetch_products') {
    header('Content-Type: application/json');

    try {
        $ajaxShop = isset($_GET['shop']) ? (string) $_GET['shop'] : '';
        if (empty($ajaxShop)) {
            echo json_encode(array('success' => false, 'error' => 'Shop parameter missing'));
            exit;
        }

        $pdo = getDatabaseConnection();
        $table = 'shops';
        $stmt = $pdo->prepare("SELECT session_access_token FROM $table WHERE shop = :shop");
        $stmt->execute(array(':shop' => $ajaxShop));
        $shopTokenData = $stmt->fetch();

        if (!$shopTokenData || empty($shopTokenData['session_access_token'])) {
            echo json_encode(array('success' => false, 'error' => 'No access token found'));
            exit;
        }
        $productsResult = fetchShopifyProducts($shopTokenData['session_access_token'], $ajaxShop);
        echo json_encode($productsResult);
    } catch (Exception $e) {
        echo json_encode(array('success' => false, 'error' => $e->getMessage()));
    }
    exit;
}

if (isset($_GET['delete_banner']) && isset($_GET['banner_id'])) {
    header('Content-Type: application/json');

    try {
        $deleteShop = isset($_GET['shop']) ? (string) $_GET['shop'] : '';
        $bannerId = (int) $_GET['banner_id'];

        if (empty($deleteShop)) {
            echo json_encode(array('success' => false, 'message' => 'Shop parameter missing'));
            exit;
        }

        $pdo = getDatabaseConnection();
        $bannerTable = (isset($app_prefix) && !empty($app_prefix)) ? $app_prefix . 'product_banners' : 'product_banners';

        $stmt = $pdo->prepare("DELETE FROM `$bannerTable` WHERE id = :id AND shop = :shop");
        $stmt->execute(array(':id' => $bannerId, ':shop' => $deleteShop));

        echo json_encode(array('success' => true, 'message' => 'Banner deleted successfully'));
    } catch (Exception $e) {
        echo json_encode(array('success' => false, 'message' => 'Delete failed: ' . $e->getMessage()));
    }
    exit;
}

$requiredConfig = array(
    'app_url' => isset($app_url) ? $app_url : '',
    'api_key' => isset($api_key) ? $api_key : '',
    'api_secret' => isset($api_secret) ? $api_secret : '',
    'db_host' => isset($db_host) ? $db_host : '',
    'db_user' => isset($db_user) ? $db_user : '',
    'db_name' => isset($db_name) ? $db_name : ''
);
$missingConfig = array();
foreach ($requiredConfig as $key => $value) {
    if ($value === null || $value === '') {
        $missingConfig[] = $key;
    }
}
if (!empty($missingConfig)) {
    http_response_code(500);
    ?>
    <!DOCTYPE html>
    <html lang="en">

    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title>Configuration Required</title>
        <style>
            body {
                font-family: Arial, sans-serif;
                background: #f8fafc;
                margin: 0;
                padding: 24px;
                color: #111827;
            }

            .config-box {
                max-width: 760px;
                margin: 24px auto;
                background: #fff;
                border: 1px solid #e5e7eb;
                border-radius: 10px;
                padding: 20px;
            }

            h1 {
                margin-top: 0;
                font-size: 22px;
            }

            ul {
                margin: 10px 0 0;
            }

            li {
                margin: 6px 0;
                font-family: monospace;
            }

            p {
                margin: 8px 0;
            }
        </style>
    </head>

    <body>
        <div class="config-box">
            <h1>App configuration is incomplete</h1>
            <p>Please set these values in <code>notifycsapp/app_config.php</code>:</p>
            <ul>
                <?php foreach ($missingConfig as $key): ?>
                    <li><?php echo htmlspecialchars((string) $key, ENT_QUOTES, 'UTF-8'); ?></li>
                <?php endforeach; ?>
            </ul>
            <p>You can use <code>notifycsapp/app_config.example.php</code> as template.</p>
        </div>
    </body>

    </html>
    <?php
    exit;
}

session_start();
$shop = isset($_GET['shop']) ? (string) $_GET['shop'] : (isset($_SESSION['shop']) ? (string) $_SESSION['shop'] : '');

$sessionToken = get_bearer_token_php53();
if ($sessionToken !== null && $sessionToken !== '') {
    $validatedToken = validate_shopify_session_token_php53($sessionToken, $api_secret, $api_key);
    if (isset($validatedToken['success']) && $validatedToken['success'] === true) {
        $shop = (string) $validatedToken['shop'];
    }
}

if ($shop === '' || $shop === null) {
    die("Shop missing");
}

$_SESSION['shop'] = $shop;
session_write_close();

$pdo = getDatabaseConnection();

$table = 'shops';
$stmt = $pdo->prepare("SELECT shop FROM $table WHERE shop = :shop");
$stmt->execute(array(':shop' => $shop));
$data = $stmt->fetch();

if ($data === false) {
    try {
        $insertStmt = $pdo->prepare("INSERT INTO $table (shop, install_date, status) VALUES (:shop, :install_date, :status)");
        $insertStmt->execute(array(
            ':shop' => $shop,
            ':install_date' => date('Y-m-d H:i:s'),
            ':status' => 'active'
        ));
        $stmt = $pdo->prepare("SELECT shop FROM $table WHERE shop = :shop");
        $stmt->execute(array(':shop' => $shop));
        $data = $stmt->fetch();
    } catch (Exception $e) {
        die("Unable to bootstrap shop installation record.");
    }

    if ($data === false) {
        die("Unable to bootstrap shop installation record.");
    }
}

$stmt = $pdo->prepare("SELECT session_access_token, session_access_token_expires_at, session_refresh_token FROM $table WHERE shop = :shop");
$stmt->execute(array(':shop' => $shop));
$tokenCheck = $stmt->fetch();

$needsTokenExchange = true;
if ($tokenCheck && !empty($tokenCheck['session_access_token'])) {
    $expTs = strtotime($tokenCheck['session_access_token_expires_at']);
    if ($expTs !== false && $expTs > time()) {
        $needsTokenExchange = false;
    }
}

$sessionTokenForExchange = get_bearer_token_php53();
if (($sessionTokenForExchange === null || $sessionTokenForExchange === '') && isset($_GET['id_token'])) {
    $sessionTokenForExchange = (string) $_GET['id_token'];
}

if ($needsTokenExchange && $sessionTokenForExchange !== null && $sessionTokenForExchange !== '') {
    $sessionTokenForExchange = preg_replace('/\s+/', '', trim($sessionTokenForExchange));

    $validatedTokenForExchange = validate_shopify_session_token_php53($sessionTokenForExchange, $api_secret, $api_key);

    if (isset($validatedTokenForExchange['success']) && $validatedTokenForExchange['success'] === true) {

        $tokenState = get_valid_shop_access_token_php53($pdo, $table, $shop, $api_key, $api_secret, $sessionTokenForExchange);

        if (isset($tokenState['success']) && $tokenState['success'] === true) {

            error_log("Auto token exchange successful for shop: $shop, source: " . $tokenState['source']);


            $_SESSION['access_token'] = $tokenState['access_token'];
        } else {

            error_log("Auto token exchange failed for shop: $shop, error: " . ($tokenState['error'] ?? 'Unknown error'));
        }
    }
}

if (isset($_GET['bootstrap_token']) && $_GET['bootstrap_token'] == '1') {
    header('Content-Type: application/json');
    try {
        $bootstrapToken = get_bearer_token_php53();
        if (($bootstrapToken === null || $bootstrapToken === '') && isset($_GET['id_token'])) {
            $bootstrapToken = (string) $_GET['id_token'];
        }
        if ($bootstrapToken !== null && $bootstrapToken !== '') {
            $bootstrapToken = preg_replace('/\s+/', '', trim($bootstrapToken));
        }
        $validatedBootstrap = validate_shopify_session_token_php53($bootstrapToken, $api_secret, $api_key);
        if (!isset($validatedBootstrap['success']) || $validatedBootstrap['success'] !== true) {
            http_response_code(401);
            $errorMessage = isset($validatedBootstrap['error']) ? (string) $validatedBootstrap['error'] : 'Missing session token';
            echo json_encode(array('success' => false, 'message' => $errorMessage));
            exit;
        }

        $shop = (string) $validatedBootstrap['shop'];
        $_SESSION['shop'] = $shop;

        $tokenState = get_valid_shop_access_token_php53($pdo, $table, $shop, $api_key, $api_secret, $bootstrapToken);
        if (!isset($tokenState['success']) || $tokenState['success'] !== true) {
            http_response_code(500);
            $errorMessage = isset($tokenState['error']) ? (string) $tokenState['error'] : 'Unable to bootstrap shop token';
            echo json_encode(array(
                'success' => false,
                'message' => $errorMessage,
                'shop' => $shop
            ));
            exit;
        }

        $sourceValue = isset($tokenState['source']) ? (string) $tokenState['source'] : 'bootstrap';
        echo json_encode(array('success' => true, 'source' => $sourceValue));
    } catch (Exception $e) {
        http_response_code(500);
        echo json_encode(array(
            'success' => false,
            'message' => 'Bootstrap exception',
            'error' => $e->getMessage()
        ));
    }
    exit;
}

$bannerTable = (isset($app_prefix) && !empty($app_prefix)) ? $app_prefix . 'product_banners' : 'product_banners';

try {
    $createTableSQL = "CREATE TABLE IF NOT EXISTS `$bannerTable` (
        `id` INT(11) NOT NULL AUTO_INCREMENT,
        `shop` VARCHAR(255) NOT NULL,
        `banner_name` VARCHAR(255) NOT NULL,
        `product_ids` TEXT NOT NULL,
        `banner_content` TEXT NOT NULL,
        `status` VARCHAR(50) DEFAULT 'active',
        `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`id`),
        KEY `idx_shop` (`shop`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    $pdo->exec($createTableSQL);
} catch (Exception $e) {
    error_log("Failed to create banner table: " . $e->getMessage());
}

try {
    $pdo = getDatabaseConnection();
    $table = "shops";

    $stmt = $pdo->prepare("SELECT session_access_token, session_access_token_expires_at, session_refresh_token FROM $table WHERE shop = :shop");
    $stmt->execute(array(':shop' => $shop));
    $shopData = $stmt->fetch();

    if (!$shopData || empty($shopData['session_access_token'])) {
        redirectToInstall($shop, $api_key, $app_url);
        exit;
    }

    $expiresAt = strtotime($shopData['session_access_token_expires_at']);
    if (!$expiresAt || $expiresAt <= time()) {
        $refreshToken = isset($shopData['session_refresh_token']) ? $shopData['session_refresh_token'] : '';
        $refreshResult = refresh_expiring_offline_token_php53($shop, $refreshToken, $api_key, $api_secret);

        if ($refreshResult['success']) {
            persist_shop_session_tokens_php53($pdo, $table, $shop, $refreshResult['data']);
            $stmt = $pdo->prepare("SELECT session_access_token FROM $table WHERE shop = :shop");
            $stmt->execute(array(':shop' => $shop));
            $newShopData = $stmt->fetch();
            $accessToken = $newShopData['session_access_token'];
        } else {
            redirectToInstall($shop, $api_key, $app_url);
            exit;
        }
    } else {
        $accessToken = $shopData['session_access_token'];
    }

    $editMode = false;
    $currentBanner = null;

    if (isset($_GET['banner_id']) && !empty($_GET['banner_id'])) {
        $bannerId = (int) $_GET['banner_id'];
        $stmt = $pdo->prepare("SELECT * FROM `$bannerTable` WHERE id = :id AND shop = :shop");
        $stmt->execute(array(':id' => $bannerId, ':shop' => $shop));
        $currentBanner = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($currentBanner) {
            $editMode = true;
            error_log("Loading specific banner in edit mode: " . $bannerId);
        }
    } else {
        $stmt = $pdo->prepare("SELECT * FROM `$bannerTable` WHERE shop = :shop ORDER BY updated_at DESC, created_at DESC LIMIT 1");
        $stmt->execute(array(':shop' => $shop));
        $currentBanner = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($currentBanner) {
            $editMode = true;
            error_log("Auto-loading most recent banner for shop: " . $shop);
        }
    }

} catch (Exception $e) {
    error_log("Error in main try block: " . $e->getMessage());
    redirectToInstall($shop, $api_key, $app_url);
    exit;
}

$existingBanners = getShopBanners($pdo, $bannerTable, $shop);
?>
<!DOCTYPE html>
<html lang="en">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Product Banner App</title>
    <link href="https://cdn.quilljs.com/1.3.6/quill.snow.css" rel="stylesheet">
    <link rel="stylesheet" href="<?php echo htmlspecialchars($app_url, ENT_QUOTES, 'UTF-8'); ?>/assets/css/index.css">
</head>

<body>
    <div class="loading-overlay" id="loadingOverlay">
        <div class="loading-spinner">
            <div class="spinner"></div>
            <div class="loading-text">Saving...</div>
        </div>
    </div>

    <div class="page-container">
        <div class="form-box">
            <div class="form-header">
                <h1><?php echo $editMode ? 'Edit Your Banner' : 'Create Your First Banner'; ?></h1>
                <p>Design banners that appear on your product pages</p>
            </div>

            <div class="form-body">
                <form id="bannerForm">
                    <div class="form-group">
                        <label>Banner name <span class="required">*</span></label>
                        <input type="text" id="bannerName" class="text-input" placeholder="e.g., Summer Sale"
                            value="<?php echo $editMode && $currentBanner ? htmlspecialchars((string) $currentBanner['banner_name'], ENT_QUOTES, 'UTF-8') : ''; ?>"
                            autocomplete="off">
                    </div>

                    <div class="form-group">
                        <label>Select Products <span class="required">*</span></label>
                        <div>
                            <button type="button" id="openProductModalBtn" class="btn-secondary"
                                style="width: 100%; text-align: center;">
                                + Select Products
                            </button>
                        </div>
                        <div id="selectedProductsContainer" class="selected-products-container"></div>
                        <div class="help-text">Click to search and select products. Selected products will appear below.
                        </div>
                    </div>

                    <div class="form-group">
                        <label>Banner content <span class="required">*</span></label>
                        <div id="editor"></div>
                    </div>

                    <div class="button-group">
                        <button type="button" id="resetBtn" class="btn-secondary">Reset</button>
                        <button type="submit"
                            class="btn-primary"><?php echo $editMode ? 'Update Banner' : 'Save Banner'; ?></button>
                    </div>
                </form>

                <div id="productModal" class="modal">
                    <div class="modal-content">
                        <div class="modal-header">
                            <h3>Select Products</h3>
                            <span class="modal-close" onclick="closeProductModal()">&times;</span>
                        </div>
                        <div class="modal-search">
                            <input type="text" id="modalSearchInput" placeholder="Search products..."
                                onkeyup="filterModalProducts()">
                        </div>
                        <div class="modal-table-container">
                            <table class="modal-products-table">
                                <thead>
                                    <tr>
                                        <th style="width: 40px;"><input type="checkbox" id="modalSelectAll"
                                                onchange="toggleSelectAllModal()"></th>
                                        <th style="width: 60px;">Image</th>
                                        <th>Product</th>
                                        <th>Price</th>
                                    </tr>
                                </thead>
                                <tbody id="modalProductsBody">
                                    <tr>
                                        <td colspan="4" style="text-align: center; padding: 40px;">
                                            <div class="spinner" style="margin: 0 auto 12px;"></div>
                                            Loading products...
                                        </td>
                                    </tr>
                                </tbody>
                            </table>
                        </div>
                        <div class="modal-pagination" id="modalPagination"></div>
                        <div class="modal-footer">
                            <button type="button" class="btn-modal-secondary"
                                onclick="closeProductModal()">Cancel</button>
                            <button type="button" class="btn-modal-primary" onclick="applyProductSelection()">Apply
                                Selection</button>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div id="toast" class="toast">
        <span id="toastIcon"></span>
        <span id="toastMessage"></span>
    </div>

    <script src="https://cdn.quilljs.com/1.3.6/quill.js"></script>
    <script>
        var shop = '<?php echo htmlspecialchars((string) $shop, ENT_QUOTES, 'UTF-8'); ?>';
        var editMode = <?php echo $editMode ? 'true' : 'false'; ?>;
        var currentBannerId = <?php echo $editMode && $currentBanner ? (int) $currentBanner['id'] : 'null'; ?>;
        var preSelectedProducts = <?php echo $editMode && $currentBanner ? json_encode(json_decode((string) $currentBanner['product_ids'], true)) : '[]'; ?>;
        var preBannerContent = <?php echo $editMode && $currentBanner ? json_encode((string) $currentBanner['banner_content']) : 'null'; ?>;

        var colorPalette = [
            '#202223', '#006ecc', '#008060', '#d82c0d', '#e67c22', '#6c6e71', '#8c9196',
            '#2e7d32', '#1976d2', '#f44336', '#9c27b0', '#ff9800', '#795548', '#607d8b',
            '#4caf50', '#2196f3', '#e91e63', '#00bcd4', '#ffc107', '#9e9e9e'
        ];
        var backgroundPalette = [
            '#ffffff', '#f3fcf4', '#e6f7ff', '#fff3f0', '#fff9e6', '#e8f0fe', '#fce4ec',
            '#f3e5f5', '#fff3e0', '#e8f5e9', '#ffebee', '#e0f2f1', '#f1f8e9', '#fbe9e7',
            '#e3f2fd', '#fce4ec', '#f3e5f5', '#fff8e1', '#efebe9', '#eceff1'
        ];

        var quill = null;
        var allProducts = [];
        var selectedProducts = {};
        var modalSelectedProducts = {};
        var modalCurrentPage = 1;
        var modalSearchTerm = '';
        var itemsPerPage = 4;

        function initQuill() {
            var toolbarOptions = [
                [{ 'header': [1, 2, 3, false] }],
                ['bold', 'italic', 'underline', 'strike'],
                [{ 'color': colorPalette }, { 'background': backgroundPalette }],
                [{ 'list': 'ordered' }, { 'list': 'bullet' }],
                [{ 'align': [] }],
                ['clean']
            ];

            quill = new Quill('#editor', {
                theme: 'snow',
                placeholder: 'Write your banner message here...',
                modules: { toolbar: toolbarOptions }
            });

            if (preBannerContent) {
                quill.root.innerHTML = preBannerContent;
            }

            quill.on('text-change', updatePreview);
        }

        function showToast(message, type) {
            var toast = document.getElementById('toast');
            var icon = document.getElementById('toastIcon');
            var text = document.getElementById('toastMessage');
            if (!type) type = 'success';

            toast.className = 'toast toast-' + type;
            icon.innerHTML = type === 'success' ? '✓' : '✗';
            text.innerHTML = message;
            toast.classList.add('show');

            setTimeout(function () {
                toast.classList.remove('show');
            }, 3000);
        }

        function setLoading(show, message) {
            var overlay = document.getElementById('loadingOverlay');
            var loadingText = overlay.querySelector('.loading-text');
            if (loadingText && message) loadingText.textContent = message;
            overlay.style.display = show ? 'flex' : 'none';
        }

        function fetchProducts() {
            var url = window.location.pathname + '?ajax=1&action=fetch_products&shop=' + encodeURIComponent(shop);
            console.log("Fetching products from URL:", url);

            var xhr = new XMLHttpRequest();
            xhr.open('GET', url, true);
            xhr.onreadystatechange = function () {
                if (xhr.readyState === 4) {
                    if (xhr.status === 200) {
                        try {
                            var result = JSON.parse(xhr.responseText);
                            if (result.success) {
                                allProducts = result.products;

                                if (preSelectedProducts && preSelectedProducts.length > 0) {
                                    for (var i = 0; i < allProducts.length; i++) {
                                        var product = allProducts[i];
                                        if (preSelectedProducts.indexOf(product.id) !== -1) {
                                            selectedProducts[product.id] = {
                                                id: product.id,
                                                title: product.title,
                                                vendor: product.vendor,
                                                price: product.price,
                                                image: product.image
                                            };
                                        }
                                    }
                                    renderSelectedProducts();
                                }

                                renderModalProducts();
                            } else {
                                showToast(result.error || 'Failed to load products', 'error');
                            }
                        } catch (e) {
                            showToast('Error parsing products', 'error');
                        }
                    } else {
                        showToast('Network error loading products', 'error');
                    }
                }
            };
            xhr.send();
        }

        function openProductModal() {
            console.log("openProductModal called");
            console.log("allProducts length:", allProducts.length);
            modalSelectedProducts = {};
            for (var id in selectedProducts) {
                modalSelectedProducts[id] = selectedProducts[id];
            }
            modalCurrentPage = 1;
            modalSearchTerm = '';
            var searchInput = document.getElementById('modalSearchInput');
            if (searchInput) searchInput.value = '';
            renderModalProducts();
            var modal = document.getElementById('productModal');
            console.log("Modal element:", modal);
            if (modal) {
                modal.style.display = 'block';
            } else {
                console.log("Modal element not found!");
            }
        }

        function closeProductModal() {
            document.getElementById('productModal').style.display = 'none';
        }

        function filterModalProducts() {
            modalSearchTerm = document.getElementById('modalSearchInput').value.toLowerCase();
            modalCurrentPage = 1;
            renderModalProducts();
        }

        function renderModalProducts() {
            console.log("renderModalProducts called");
            console.log("allProducts length:", allProducts.length);
            var filteredProducts = [];
            for (var i = 0; i < allProducts.length; i++) {
                var product = allProducts[i];
                if (modalSearchTerm === '' || product.title.toLowerCase().indexOf(modalSearchTerm) !== -1 ||
                    product.vendor.toLowerCase().indexOf(modalSearchTerm) !== -1) {
                    filteredProducts.push(product);
                }
            }

            var totalPages = Math.ceil(filteredProducts.length / itemsPerPage);
            var startIndex = (modalCurrentPage - 1) * itemsPerPage;
            var paginatedProducts = filteredProducts.slice(startIndex, startIndex + itemsPerPage);

            var tbody = document.getElementById('modalProductsBody');

            if (paginatedProducts.length === 0) {
                tbody.innerHTML = '<tr><td colspan="4" style="text-align: center; padding: 40px;">No products found</td></tr>';
                document.getElementById('modalPagination').innerHTML = '';
                return;
            }

            var html = '';
            for (var i = 0; i < paginatedProducts.length; i++) {
                var product = paginatedProducts[i];
                var isChecked = modalSelectedProducts[product.id] ? 'checked' : '';
                html += '<tr>';
                html += '<td><input type="checkbox" class="modal-product-checkbox" data-id="' + escapeHtml(product.id) + '" ' + isChecked + ' onchange="toggleModalProduct(this)"></td>';
                html += '<td>';
                if (product.image) {
                    html += '<img class="modal-product-img" src="' + escapeHtml(product.image) + '" alt="' + escapeHtml(product.title) + '">';
                } else {
                    html += '<div style="width:40px;height:40px;background:#f1f2f4;border-radius:4px;display:flex;align-items:center;justify-content:center;">📷</div>';
                }
                html += '</td>';
                html += '<td><strong>' + escapeHtml(product.title) + '</strong><br><span style="font-size:11px;color:#6c6e71;">' + escapeHtml(product.vendor) + '</span></td>';
                html += '<td>$' + parseFloat(product.price).toFixed(2) + '</td>';
                html += '</tr>';
            }
            tbody.innerHTML = html;
            renderModalPagination(totalPages);
            updateModalSelectAll();
        }

        function renderModalPagination(totalPages) {
            var paginationDiv = document.getElementById('modalPagination');
            if (totalPages <= 1) {
                paginationDiv.innerHTML = '';
                return;
            }

            var html = '';
            if (modalCurrentPage > 1) {
                html += '<button onclick="changeModalPage(' + (modalCurrentPage - 1) + ')">← Previous</button>';
            }

            var startPage = Math.max(1, modalCurrentPage - 2);
            var endPage = Math.min(totalPages, startPage + 4);

            for (var i = startPage; i <= endPage; i++) {
                html += '<button onclick="changeModalPage(' + i + ')" class="' + (i === modalCurrentPage ? 'active' : '') + '">' + i + '</button>';
            }

            if (modalCurrentPage < totalPages) {
                html += '<button onclick="changeModalPage(' + (modalCurrentPage + 1) + ')">Next →</button>';
            }

            paginationDiv.innerHTML = html;
        }

        function changeModalPage(page) {
            modalCurrentPage = page;
            renderModalProducts();
        }

        function toggleModalProduct(checkbox) {
            var productId = checkbox.getAttribute('data-id');
            if (checkbox.checked) {
                for (var i = 0; i < allProducts.length; i++) {
                    if (allProducts[i].id == productId) {
                        modalSelectedProducts[productId] = {
                            id: productId,
                            title: allProducts[i].title,
                            vendor: allProducts[i].vendor,
                            price: allProducts[i].price,
                            image: allProducts[i].image
                        };
                        break;
                    }
                }
            } else {
                delete modalSelectedProducts[productId];
            }
            updateModalSelectAll();
        }

        function toggleSelectAllModal() {
            var selectAll = document.getElementById('modalSelectAll');
            var checkboxes = document.querySelectorAll('.modal-product-checkbox');
            for (var i = 0; i < checkboxes.length; i++) {
                var checkbox = checkboxes[i];
                var productId = checkbox.getAttribute('data-id');
                if (selectAll.checked) {
                    checkbox.checked = true;
                    for (var j = 0; j < allProducts.length; j++) {
                        if (allProducts[j].id == productId) {
                            modalSelectedProducts[productId] = {
                                id: productId,
                                title: allProducts[j].title,
                                vendor: allProducts[j].vendor,
                                price: allProducts[j].price,
                                image: allProducts[j].image
                            };
                            break;
                        }
                    }
                } else {
                    checkbox.checked = false;
                    delete modalSelectedProducts[productId];
                }
            }
        }

        function updateModalSelectAll() {
            var checkboxes = document.querySelectorAll('.modal-product-checkbox');
            var selectAll = document.getElementById('modalSelectAll');
            if (selectAll && checkboxes.length > 0) {
                var allChecked = true;
                for (var i = 0; i < checkboxes.length; i++) {
                    if (!checkboxes[i].checked) {
                        allChecked = false;
                        break;
                    }
                }
                selectAll.checked = allChecked;
            }
        }

        function applyProductSelection() {
            selectedProducts = {};
            for (var id in modalSelectedProducts) {
                selectedProducts[id] = modalSelectedProducts[id];
            }
            renderSelectedProducts();
            closeProductModal();
            showToast('Product selection updated', 'success');
        }

        function removeProduct(productId) {
            delete selectedProducts[productId];
            renderSelectedProducts();
            showToast('Product removed', 'success');
        }

        function renderSelectedProducts() {
            var container = document.getElementById('selectedProductsContainer');
            var count = Object.keys(selectedProducts).length;

            if (count === 0) {
                container.innerHTML = '<div style="color: #6c6e71; font-size: 12px; padding: 8px 0;">No products selected</div>';
                return;
            }

            var html = '';
            for (var id in selectedProducts) {
                var product = selectedProducts[id];
                html += '<div class="product-tag">';
                html += '<img class="product-tag-img" src="' + (product.image || 'data:image/svg+xml,%3Csvg xmlns=\'http://www.w3.org/2000/svg\' width=\'20\' height=\'20\' viewBox=\'0 0 24 24\' fill=\'%23c9cccf\'%3E%3Crect width=\'24\' height=\'24\'/%3E%3C/svg%3E') + '" alt="">';
                html += '<span class="product-tag-name" title="' + escapeHtml(product.title) + '">' + escapeHtml(product.title.substring(0, 40)) + (product.title.length > 40 ? '...' : '') + '</span>';
                html += '<span class="product-tag-remove" onclick="removeProduct(\'' + id.replace(/'/g, "\\'") + '\')">&times;</span>';
                html += '</div>';
            }
            container.innerHTML = html;
        }

        function updatePreview() {
            var bannerName = document.getElementById('bannerName').value || 'Banner name';
            var content = quill ? (quill.root.innerHTML || 'Your banner content will appear here...') : 'Your banner content will appear here...';

            var previewBannerName = document.getElementById('previewBannerName');
            var previewContent = document.getElementById('previewContent');

            if (previewBannerName) {
                previewBannerName.textContent = bannerName;
            }
            if (previewContent) {
                previewContent.innerHTML = content;
            }
        }

        function resetForm() {
            document.getElementById('bannerName').value = '';
            selectedProducts = {};
            renderSelectedProducts();
            if (quill) quill.setContents([]);
            updatePreview();
            showToast('Form has been reset', 'success');
        }

        async function saveBanner(event) {
            event.preventDefault();

            var bannerName = document.getElementById('bannerName').value.trim();
            var selectedProductsArray = [];
            for (var id in selectedProducts) {
                selectedProductsArray.push(id);
            }
            var bannerContent = quill ? quill.root.innerHTML : '';

            if (!bannerName) {
                showToast('Please enter a banner name', 'error');
                document.getElementById('bannerName').focus();
                return;
            }

            if (selectedProductsArray.length === 0) {
                showToast('Please select at least one product', 'error');
                return;
            }

            if (!bannerContent || bannerContent === '<p><br></p>') {
                showToast('Please enter banner content', 'error');
                return;
            }

            setLoading(true, 'Saving banner...');

            var data = {
                banner_name: bannerName,
                product_ids: selectedProductsArray,
                banner_content: bannerContent,
                shop: shop
            };

            if (editMode && currentBannerId) {
                data.banner_id = currentBannerId;
            }

            try {
                var response = await fetch(window.location.pathname, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(data)
                });

                var result = await response.json();

                if (result.success) {
                    showToast(result.message || (editMode ? 'Banner updated successfully!' : 'Banner saved successfully!'), 'success');
                    setTimeout(function () {
                        window.location.href = '?shop=' + encodeURIComponent(shop);
                    }, 1500);
                } else {
                    showToast(result.message || 'Failed to save banner', 'error');
                }
            } catch (error) {
                showToast('Error saving banner: ' + error.message, 'error');
            } finally {
                setLoading(false);
            }
        }

        function deleteBanner(bannerId) {
            if (confirm('Are you sure you want to delete this banner?')) {
                var xhr = new XMLHttpRequest();
                xhr.open('GET', window.location.pathname + '?delete_banner=1&banner_id=' + bannerId + '&shop=' + encodeURIComponent(shop), true);
                xhr.onreadystatechange = function () {
                    if (xhr.readyState === 4 && xhr.status === 200) {
                        try {
                            var result = JSON.parse(xhr.responseText);
                            if (result.success) {
                                showToast('Banner deleted successfully', 'success');
                                setTimeout(function () {
                                    window.location.reload();
                                }, 1000);
                            } else {
                                showToast(result.message || 'Delete failed', 'error');
                            }
                        } catch (e) {
                            showToast('Error processing delete', 'error');
                        }
                    }
                };
                xhr.send();
            }
        }

        function escapeHtml(str) {
            if (!str) return '';
            return str.replace(/[&<>]/g, function (m) {
                if (m === '&') return '&amp;';
                if (m === '<') return '&lt;';
                if (m === '>') return '&gt;';
                return m;
            });
        }

        window.onclick = function (event) {
            var modal = document.getElementById('productModal');
            if (event.target === modal) {
                closeProductModal();
            }
        }

        document.addEventListener('DOMContentLoaded', function () {
            initQuill();
            fetchProducts();
            updatePreview();

            document.getElementById('bannerName').addEventListener('input', updatePreview);
            document.getElementById('resetBtn').addEventListener('click', resetForm);
            document.getElementById('bannerForm').addEventListener('submit', saveBanner);
            document.getElementById('openProductModalBtn').addEventListener('click', openProductModal);
        });
    </script>
</body>

</html>