<?php

function syncBannerToMetafield($shop, $bannerContent, $productIds)
{

    require_once __DIR__ . '/config/db.php';
    require_once __DIR__ . '/app_config.php';

    try {
        $pdo = getDatabaseConnection();

        $stmt = $pdo->prepare("SELECT session_access_token FROM shops WHERE shop = :shop");
        $stmt->execute(array(':shop' => $shop));
        $shopData = $stmt->fetch();

        if (!$shopData || empty($shopData['session_access_token'])) {
            return array('success' => false, 'message' => 'Access token not found');
        }

        $accessToken = $shopData['session_access_token'];
        $productIdsString = implode(',', $productIds);

        $ch = curl_init("https://{$shop}/admin/api/2024-04/graphql.json");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode(array('query' => 'query { shop { id } }')));
        curl_setopt($ch, CURLOPT_HTTPHEADER, array(
            'Content-Type: application/json',
            'X-Shopify-Access-Token: ' . $accessToken
        ));
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($httpCode !== 200) {
            return array('success' => false, 'message' => 'Failed to fetch shop ID', 'http_code' => $httpCode);
        }

        $result = json_decode($response, true);
        if (!isset($result['data']['shop']['id'])) {
            return array('success' => false, 'message' => 'Could not fetch shop ID');
        }

        $ownerId = $result['data']['shop']['id'];

        $metafieldValue = array(
            'banner_html' => $bannerContent,
            'product_ids' => $productIdsString,
            'last_updated' => date('Y-m-d H:i:s')
        );

        $query = '
        mutation metafieldsSet($metafields: [MetafieldsSetInput!]!) {
            metafieldsSet(metafields: $metafields) {
                metafields {
                    id
                    key
                    namespace
                    value
                }
                userErrors {
                    field
                    message
                }
            }
        }';

        $variables = array(
            'metafields' => array(
                array(
                    'ownerId' => $ownerId,
                    'namespace' => 'custom',
                    'key' => 'product_banner_data',
                    'value' => json_encode($metafieldValue),
                    'type' => 'json'
                )
            )
        );

        $url = "https://{$shop}/admin/api/2024-04/graphql.json";
        $postFields = json_encode(array('query' => $query, 'variables' => $variables));

        $ch = curl_init($url);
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

        if ($httpCode === 200) {
            $result = json_decode($response, true);
            if (isset($result['data']['metafieldsSet']['userErrors']) && !empty($result['data']['metafieldsSet']['userErrors'])) {
                return array('success' => false, 'message' => $result['data']['metafieldsSet']['userErrors'][0]['message']);
            } else {
                return array('success' => true, 'message' => 'Metafield synced successfully');
            }
        } else {
            return array('success' => false, 'message' => 'Failed to sync metafield', 'http_code' => $httpCode);
        }

    } catch (Exception $e) {
        return array('success' => false, 'message' => $e->getMessage());
    }
}
?>