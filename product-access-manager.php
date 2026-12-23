<?php
/**
 * Plugin Name: Product Access Manager
 * Plugin URI: 
 * Description: ACF-based product access control with session-based caching. Auto-detects restricted catalogs, uses fast post__not_in exclusion. HP and DCG catalogs public.
 * Version: 2.17.0
 * Author: Amnon Manneberg
 * Author URI: 
 * Requires at least: 5.8
 * Requires PHP: 8.0
 * WC requires at least: 6.0
 * WC tested up to: 10.0
 * 
 * @package ProductAccessManager
 * @version 2.0.0 - Major refactor: ACF-based, security-first architecture
 * @version 2.0.7 - CRITICAL FIX: Restored v1.9.0 working selectors including data-object attribute
 * @version 2.0.8 - Use remove() instead of hide() to completely eliminate filtered items from DOM
 * @version 2.0.9 - FIX: Removed incorrect data-object attribute, restored exact v1.9.0 ID extraction and selectors
 * @version 2.1.0 - Added filtering for FiboSearch right panel (details view on hover/selection)
 * @version 2.1.1 - FIX: Run filter multiple times with delays to catch FiboSearch re-renders
 * @version 2.15.1 - Added typed allow/deny/unknown product access contract and gate precedence correction
 * @version 2.16.0 - FiboSearch filter fetches the restricted list lazily (first search interaction), not on page load
 * @version 2.15.2 - Declared compatibility with WooCommerce High-Performance Order Storage
 * @author Amnon Manneberg
 */

// Exit if accessed directly
if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

/**
 * Declare compatibility with WooCommerce High-Performance Order Storage.
 *
 * Product Access Manager reads product catalog metadata only and does not read
 * or write WooCommerce order storage directly.
 */
function pam_declare_hpos_compatibility() {
    if ( class_exists( Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables',
            __FILE__,
            true
        );
    }
}
add_action( 'before_woocommerce_init', 'pam_declare_hpos_compatibility' );

// Define plugin constants
define( 'PAM_VERSION', '2.17.0' );
define( 'PAM_PLUGIN_FILE', __FILE__ );
define( 'PAM_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

// Debug mode - set to false in production
define( 'PAM_DEBUG', false );
define( 'PAM_ACCESS_ALLOW', 'allow' );
define( 'PAM_ACCESS_DENY', 'deny' );
define( 'PAM_ACCESS_UNKNOWN', 'unknown' );

/**
 * Debug logging function
 * Only logs when PAM_DEBUG is enabled
 */
if ( ! function_exists( 'pam_log' ) ) {
    function pam_log( $message ) {
        if ( defined( 'PAM_DEBUG' ) && PAM_DEBUG ) {
            $version = defined( 'PAM_VERSION' ) ? PAM_VERSION : 'unknown';
            error_log( '[PAM v' . $version . '] ' . $message );
        }
    }
}

/**
 * Normalize a product input to a product ID for public contract calls.
 *
 * @param int|WC_Product $product Product ID or WooCommerce product object.
 * @return int Product ID, or 0 when no usable product could be resolved.
 */
function pam_normalize_product_id( $product ) {
    if ( class_exists( 'WC_Product' ) && $product instanceof WC_Product ) {
        return (int) $product->get_id();
    }

    return absint( $product );
}

/**
 * Convert an ACF catalog value to the matching access role.
 *
 * @param string $catalog Catalog value, e.g. Vimergy_catalog.
 * @return string Role slug, e.g. access-vimergy-user.
 */
function pam_catalog_to_access_role( $catalog ) {
    $brand = strtolower( str_replace( '_catalog', '', (string) $catalog ) );
    return 'access-' . $brand . '-user';
}

/**
 * Base shape for the public product-access contract.
 *
 * Product Access Manager owns only catalog/role access state. It does not own
 * inventory, stock, cart admission, checkout, payment, order, or auth truth.
 *
 * @param int    $product_id Product ID.
 * @param string $status Access status.
 * @param string $reason Machine-readable reason.
 * @return array Contract payload.
 */
function pam_build_product_access_contract( $product_id, $status, $reason ) {
    return array(
        'contract' => 'product-access-manager/product-access',
        'version' => '1.0',
        'status' => $status,
        'reason' => $reason,
        'product_id' => (int) $product_id,
        'can_view' => PAM_ACCESS_DENY !== $status,
        'purchase_effect' => PAM_ACCESS_DENY === $status ? 'deny' : 'passthrough',
        'is_restricted' => null,
        'catalogs' => array(),
        'restricted_catalogs' => array(),
        'required_roles' => array(),
        'matched_roles' => array(),
        'owner_boundaries' => array(
            'access' => 'product-access-manager',
            'stock' => 'WooCommerce/HP-Inventory',
            'cart_checkout' => 'HP-Checkout',
            'auth_session' => 'WordPress/HP-Login',
        ),
    );
}

/**
 * Public fail-soft product-access contract.
 *
 * Status meanings:
 * - allow: PAM evaluated catalog/role access and did not deny the product.
 * - deny: PAM evaluated access and the current/supplied user lacks permission.
 * - unknown: PAM could not evaluate access; callers may render fail-soft but
 *   must continue to defer stock/cart/purchase truth to Woo/HP owners.
 *
 * @param int|WC_Product $product Product ID or WooCommerce product object.
 * @param int|null       $user_id User ID, or null for the current user.
 * @return array Access contract payload.
 */
function pam_get_product_access_contract( $product, $user_id = null ) {
    $product_id = pam_normalize_product_id( $product );

    if ( $product_id <= 0 ) {
        return pam_build_product_access_contract( 0, PAM_ACCESS_UNKNOWN, 'invalid_product' );
    }

    if ( current_user_can( 'manage_woocommerce' ) ) {
        $contract = pam_build_product_access_contract( $product_id, PAM_ACCESS_ALLOW, 'admin_override' );
        $contract['is_restricted'] = false;
        return $contract;
    }

    if ( ! function_exists( 'get_field' ) ) {
        return pam_build_product_access_contract( $product_id, PAM_ACCESS_UNKNOWN, 'acf_unavailable' );
    }

    try {
        $catalogs = get_field( 'site_catalog', $product_id );
        $catalogs = array_values( array_filter( (array) $catalogs ) );
        $restricted_catalogs = pam_get_restricted_catalogs();
    } catch ( Throwable $e ) {
        return pam_build_product_access_contract( $product_id, PAM_ACCESS_UNKNOWN, 'catalog_lookup_error' );
    }

    $required_roles = array();
    foreach ( $catalogs as $catalog ) {
        if ( in_array( $catalog, $restricted_catalogs, true ) ) {
            $required_roles[] = pam_catalog_to_access_role( $catalog );
        }
    }
    $required_roles = array_values( array_unique( $required_roles ) );

    if ( empty( $required_roles ) ) {
        $contract = pam_build_product_access_contract( $product_id, PAM_ACCESS_ALLOW, empty( $catalogs ) ? 'no_catalog' : 'public_catalog' );
        $contract['is_restricted'] = false;
        $contract['catalogs'] = $catalogs;
        $contract['restricted_catalogs'] = array_values( $restricted_catalogs );
        return $contract;
    }

    if ( ! $user_id ) {
        $user_id = get_current_user_id();
    }

    $contract = pam_build_product_access_contract( $product_id, PAM_ACCESS_DENY, 'login_required' );
    $contract['is_restricted'] = true;
    $contract['catalogs'] = $catalogs;
    $contract['restricted_catalogs'] = array_values( $restricted_catalogs );
    $contract['required_roles'] = $required_roles;

    if ( ! $user_id ) {
        return $contract;
    }

    $user = get_userdata( $user_id );
    if ( ! $user ) {
        $contract['reason'] = 'user_unavailable';
        return $contract;
    }

    $matched_roles = array_values( array_intersect( $required_roles, (array) $user->roles ) );
    if ( ! empty( $matched_roles ) ) {
        $contract['status'] = PAM_ACCESS_ALLOW;
        $contract['reason'] = 'required_role_matched';
        $contract['can_view'] = true;
        $contract['purchase_effect'] = 'passthrough';
        $contract['matched_roles'] = $matched_roles;
        return $contract;
    }

    $contract['reason'] = 'missing_required_role';
    return $contract;
}

/**
 * Compose PAM access with downstream stock/purchasability state.
 *
 * Precedence for native product-page consumers:
 * 1. PAM deny hides the product and blocks purchase attempts.
 * 2. PAM allow/unknown renders fail-soft and defers purchasability to Woo,
 *    HP-Inventory, and HP-Checkout.
 * 3. Unknown stock/purchasability remains unknown; PAM must not fill it in.
 *
 * @param int|WC_Product|array $product_or_access Product input or an access contract.
 * @param int|null             $user_id User ID when a product is supplied.
 * @param bool|null            $woo_purchasable WooCommerce purchasable truth, if known.
 * @param string               $stock_status Stock state: available, unavailable, or unknown.
 * @return array Composition contract.
 */
function pam_compose_product_access_and_stock_state( $product_or_access, $user_id = null, $woo_purchasable = null, $stock_status = 'unknown' ) {
    $access = is_array( $product_or_access ) && isset( $product_or_access['status'] )
        ? $product_or_access
        : pam_get_product_access_contract( $product_or_access, $user_id );

    $normalized_stock = in_array( $stock_status, array( 'available', 'unavailable' ), true ) ? $stock_status : 'unknown';
    $page_visibility = PAM_ACCESS_DENY === $access['status'] ? 'hide' : 'show';
    if ( PAM_ACCESS_UNKNOWN === $access['status'] ) {
        $page_visibility = 'show_fail_soft';
    }

    $purchase_state = 'unknown';
    $purchase_owner = 'WooCommerce/HP-Inventory/HP-Checkout';
    $purchase_reason = 'defer_to_downstream';

    if ( PAM_ACCESS_DENY === $access['status'] ) {
        $purchase_state = 'blocked';
        $purchase_owner = 'product-access-manager';
        $purchase_reason = 'access_denied';
    } elseif ( false === $woo_purchasable || 'unavailable' === $normalized_stock ) {
        $purchase_state = 'blocked';
        $purchase_reason = false === $woo_purchasable ? 'woocommerce_not_purchasable' : 'stock_unavailable';
    } elseif ( true === $woo_purchasable && 'available' === $normalized_stock ) {
        $purchase_state = 'available';
        $purchase_reason = 'downstream_available';
    }

    return array(
        'contract' => 'product-access-manager/product-access-stock-composition',
        'version' => '1.0',
        'access_status' => $access['status'],
        'access_reason' => $access['reason'],
        'stock_status' => $normalized_stock,
        'page_visibility' => $page_visibility,
        'purchase_state' => $purchase_state,
        'purchase_owner' => $purchase_owner,
        'purchase_reason' => $purchase_reason,
        'access' => $access,
    );
}

// ============================================================================
// CORE INITIALIZATION
// ============================================================================

/**
 * Initialize WooCommerce-dependent hooks
 * Runs on 'init' to ensure WooCommerce and ACF are loaded
 */
add_action( 'init', function () {
    pam_log( 'Init - registering hooks for user ' . ( is_user_logged_in() ? get_current_user_id() : 'guest' ) );
    
    if ( ! class_exists( 'WooCommerce' ) ) {
        pam_log( 'WooCommerce not loaded - skipping hooks' );
        return;
    }

    // Product visibility filters (reveal to authorized users)
    add_filter( 'woocommerce_product_is_visible', 'pam_reveal_product', 10, 2 );
    add_filter( 'woocommerce_variation_is_visible', 'pam_reveal_variation', 10, 4 );
    add_filter( 'woocommerce_is_purchasable', 'pam_allow_purchase', 10, 2 );
    
    // Single product page protection
    add_action( 'template_redirect', 'pam_protect_single_product' );

    // Search engines: restricted products 404 for guests, so keep them out of the Yoast sitemap
    add_filter( 'wpseo_exclude_from_sitemap_by_post_ids', 'pam_exclude_restricted_from_sitemap' );
    
    // Query filters (reveal restricted products to authorized users)
    add_action( 'pre_get_posts', 'pam_modify_query', 5 ); // Priority 5 - run early
    add_action( 'pre_get_posts', 'pam_filter_fibosearch_post_in', 900002 ); // AFTER FiboSearch (priority 900001)
    
    // Filter wc_get_products() calls (catches sliders, widgets, related products, etc.)
    add_filter( 'woocommerce_product_data_store_cpt_get_products_query', 'pam_filter_wc_get_products', 10, 2 );
    
    // Cache invalidation hooks
    add_action( 'wp_login', 'pam_clear_user_cache_on_login', 10, 2 );
    add_action( 'wp_logout', 'pam_clear_user_cache_on_logout' );
    add_action( 'set_user_role', 'pam_clear_user_cache_on_role_change', 10, 3 );
    add_action( 'add_user_role', 'pam_clear_user_cache_on_role_add', 10, 2 );
    add_action( 'remove_user_role', 'pam_clear_user_cache_on_role_remove', 10, 2 );
    
    pam_log( 'WooCommerce hooks registered' );
} );

/**
 * Initialize FiboSearch dropdown filtering (client-side only)
 * 
 * ARCHITECTURE NOTE:
 * - Search results page: Handled by pam_filter_fibosearch_post_in() at priority 900002
 * - Dropdown: Handled by client-side JS (SHORTINIT mode bypasses PHP hooks)
 */
add_action( 'plugins_loaded', function () {
    // Client-side filtering for dropdown (SHORTINIT mode)
    add_action( 'wp_enqueue_scripts', 'pam_enqueue_fibo_filter_script' );
    add_action( 'wp_ajax_pam_get_restricted_data', 'pam_ajax_get_restricted_data' );
    add_action( 'wp_ajax_nopriv_pam_get_restricted_data', 'pam_ajax_get_restricted_data' );
    
    pam_log( 'FiboSearch dropdown filtering initialized (client-side)' );
}, 5 );

// ============================================================================
// CORE HELPER FUNCTIONS
// ============================================================================

/**
 * Get list of PUBLIC catalogs (catalogs that don't require special access)
 * 
 * SINGLE SOURCE OF TRUTH for which catalogs should remain public.
 * Any catalog NOT in this list will automatically require role-based access.
 * 
 * This is the INVERSE approach - we define what's public, everything else is restricted.
 * 
 * To add a new PUBLIC catalog:
 * 1. Add catalog name to this array (e.g., 'NewPublic_catalog')
 * 
 * To add a new RESTRICTED catalog:
 * 1. Add catalog choice to ACF field (e.g., 'Gaia_catalog')
 * 2. Create corresponding user role (e.g., 'access-gaia-user')
 * 3. That's it! No code changes needed - it auto-detects!
 * 
 * @return array List of public catalog names (e.g., ['HP_catalog', 'DCG_catalog'])
 */
function pam_get_public_catalogs() {
    return array(
        'HP_catalog',
        'DCG_catalog',
        // Add future PUBLIC catalogs here if needed:
        // 'FreeProducts_catalog',
    );
}

/**
 * Get all possible catalog values from ACF field
 * 
 * This dynamically discovers all catalogs by checking:
 * 1. ACF field choices (if field object is available)
 * 2. Existing products with site_catalog set (fallback)
 * 
 * @return array All catalog values (e.g., ['Vimergy_catalog', 'HP_catalog', 'DCG_catalog', 'Gaia_catalog'])
 */
function pam_get_all_catalogs() {
    $all_catalogs = array();
    
    // Try to get from ACF field choices first
    if ( function_exists( 'acf_get_field' ) ) {
        $field = acf_get_field( 'site_catalog' );
        if ( $field && ! empty( $field['choices'] ) ) {
            $all_catalogs = array_keys( $field['choices'] );
        }
    }
    
    // Fallback: Get from existing products
    if ( empty( $all_catalogs ) ) {
        global $wpdb;
        $results = $wpdb->get_col( 
            "SELECT DISTINCT meta_value 
             FROM {$wpdb->postmeta} 
             WHERE meta_key = 'site_catalog' 
             AND meta_value LIKE '%_catalog'"
        );
        
        if ( ! empty( $results ) ) {
            foreach ( $results as $serialized ) {
                // ACF stores as serialized array
                $unserialized = maybe_unserialize( $serialized );
                if ( is_array( $unserialized ) ) {
                    $all_catalogs = array_merge( $all_catalogs, $unserialized );
        } else {
                    $all_catalogs[] = $unserialized;
                }
            }
            $all_catalogs = array_unique( $all_catalogs );
        }
    }
    
    // Filter out empty values
    $all_catalogs = array_filter( $all_catalogs );
    
    return $all_catalogs;
}

/**
 * Get list of RESTRICTED catalogs (catalogs that require role-based access)
 * 
 * AUTO-DETECTS restricted catalogs by:
 * 1. Getting all catalogs from ACF field or database
 * 2. Excluding public catalogs from pam_get_public_catalogs()
 * 3. Everything else is automatically restricted!
 * 
 * NO CODE CHANGES NEEDED to add new restricted catalogs:
 * - Just add catalog to ACF field choices (e.g., 'Gaia_catalog')
 * - Create corresponding role (e.g., 'access-gaia-user')
 * - Plugin auto-detects and restricts it!
 * 
 * @return array List of restricted catalog names (auto-detected)
 */
function pam_get_restricted_catalogs() {
    $all_catalogs = pam_get_all_catalogs();
    $public_catalogs = pam_get_public_catalogs();
    
    // Restricted = All catalogs MINUS public catalogs
    $restricted_catalogs = array_diff( $all_catalogs, $public_catalogs );
    
    pam_log( 'Auto-detected catalogs - All: ' . implode( ', ', $all_catalogs ) . 
             ' | Public: ' . implode( ', ', $public_catalogs ) . 
             ' | Restricted: ' . implode( ', ', $restricted_catalogs ) );
    
    return array_values( $restricted_catalogs );
}

// ============================================================================
// SESSION-BASED CACHING (Performance Optimization)
// ============================================================================

/**
 * Get blocked product IDs for current user (cached)
 * 
 * Returns product IDs that should be hidden from current user.
 * Cached per user for 30 minutes for performance.
 * FAIL-SECURE: On error, hides all restricted products.
 * 
 * @param int|null $user_id User ID (null = current user)
 * @return array Product IDs to block
 */
function pam_get_blocked_products_cached( $user_id = null ) {
    if ( ! $user_id ) {
        $user_id = get_current_user_id();
    }
    
    // Cache key
    $cache_key = $user_id ? 'pam_hidden_products_' . $user_id : 'pam_hidden_products_guest';
    $lock_key = $cache_key . '_building';
    
    // Try cache first (performance layer)
    $blocked = get_transient( $cache_key );
    if ( $blocked !== false ) {
        pam_log( 'Cache HIT for ' . $cache_key . ' - ' . count( $blocked ) . ' blocked products' );
        return $blocked;
    }
    
    // Check if another process is already building the cache
    $is_building = get_transient( $lock_key );
    if ( $is_building ) {
        pam_log( 'Cache is being rebuilt by another process - waiting...' );
        
        // Wait briefly and retry (max 3 attempts)
        for ( $i = 0; $i < 3; $i++ ) {
            usleep( 100000 ); // 100ms
            $blocked = get_transient( $cache_key );
            if ( $blocked !== false ) {
                pam_log( 'Cache became available after waiting' );
                return $blocked;
            }
        }
        
        // Still not ready - fail secure by blocking all restricted products
        pam_log( 'Cache still building after wait - using fail-secure mode' );
        return pam_get_restricted_product_ids();
    }
    
    // Set lock to prevent concurrent rebuilds (5 second lock)
    set_transient( $lock_key, true, 5 );
    pam_log( 'Cache MISS for ' . $cache_key . ' - rebuilding (lock acquired)' );
    
    // Calculate (security layer)
    try {
        $blocked = pam_calculate_blocked_products( $user_id );
        
        // Sanity check (fail-secure)
        if ( empty( $blocked ) ) {
            $all_restricted = pam_get_restricted_product_ids();
            if ( ! empty( $all_restricted ) && ! pam_user_has_any_access_role( $user_id ) ) {
                pam_log( 'FAIL-SECURE: Empty blocked list but user has no access roles - blocking all restricted' );
                $blocked = $all_restricted;
            }
        }
        
    } catch ( Exception $e ) {
        pam_log( 'ERROR calculating blocked products: ' . $e->getMessage() );
        $blocked = pam_get_restricted_product_ids(); // Fail secure
    }
    
    // Cache for 30 minutes
    set_transient( $cache_key, $blocked, 30 * MINUTE_IN_SECONDS );
    
    // Release lock
    delete_transient( $lock_key );
    
    pam_log( 'Cache SAVED for ' . $cache_key . ' - ' . count( $blocked ) . ' blocked products (lock released)' );
    
    return $blocked;
}

/**
 * Calculate which products should be blocked for user
 * 
 * @param int|null $user_id User ID (0 = guest)
 * @return array Product IDs to block
 */
function pam_calculate_blocked_products( $user_id ) {
    // Admin/shop managers see everything
    if ( current_user_can( 'manage_woocommerce' ) ) {
        pam_log( 'Admin user - no products blocked' );
        return array();
    }
    
    // Get all restricted product IDs
    $restricted_products = pam_get_restricted_product_ids();
    if ( empty( $restricted_products ) ) {
        pam_log( 'No restricted products exist - nothing to block' );
        return array();
    }
    
    pam_log( 'Found ' . count( $restricted_products ) . ' restricted products total' );
    
    // Guest users: block all restricted products
    if ( ! $user_id ) {
        pam_log( 'Guest user - blocking all ' . count( $restricted_products ) . ' restricted products' );
        return $restricted_products;
    }
    
    // Logged-in users: check which catalogs they can access
    $user = get_userdata( $user_id );
    if ( ! $user ) {
        pam_log( 'Invalid user ID ' . $user_id . ' - blocking all restricted products' );
        return $restricted_products;
    }
    
    $user_accessible_catalogs = array();
    foreach ( $user->roles as $role ) {
        if ( strpos( $role, 'access-' ) === 0 ) {
            // Convert role to catalog
            // "access-vimergy-user" → "Vimergy_catalog"
            $brand = str_replace( array( 'access-', '-user' ), '', $role );
            $catalog = ucfirst( $brand ) . '_catalog';
            $user_accessible_catalogs[] = $catalog;
        }
    }
    
    // No access roles: block everything
    if ( empty( $user_accessible_catalogs ) ) {
        pam_log( 'User ' . $user_id . ' has no access roles - blocking all restricted products' );
        return $restricted_products;
    }
    
    pam_log( 'User ' . $user_id . ' has access to catalogs: ' . implode( ', ', $user_accessible_catalogs ) );
    
    // Filter: only block products user can't access
    $blocked = array();
    foreach ( $restricted_products as $product_id ) {
        $product_catalog = get_field( 'site_catalog', $product_id );
        if ( ! $product_catalog ) {
            continue; // Not restricted
        }
        
        // Check if user has access to this product's catalog
        $product_catalogs = is_array( $product_catalog ) ? $product_catalog : array( $product_catalog );
        $has_access = false;
        foreach ( $product_catalogs as $cat ) {
            if ( in_array( $cat, $user_accessible_catalogs, true ) ) {
                $has_access = true;
                break;
            }
        }
        
        if ( ! $has_access ) {
            $blocked[] = $product_id;
        }
    }
    
    pam_log( 'User ' . $user_id . ' - blocking ' . count( $blocked ) . ' of ' . count( $restricted_products ) . ' restricted products' );
    
    return $blocked;
}

/**
 * Check if user has any access-* role
 * 
 * @param int|null $user_id User ID
 * @return bool True if user has at least one access role
 */
function pam_user_has_any_access_role( $user_id ) {
    if ( ! $user_id ) {
            return false;
        }
    $user = get_userdata( $user_id );
    if ( ! $user ) {
        return false;
    }
    foreach ( $user->roles as $role ) {
        if ( strpos( $role, 'access-' ) === 0 ) {
            return true;
        }
    }
        return false;
    }

/**
 * Get ALL restricted products (cached, not user-specific)
 * 
 * Used by sliders - returns ALL products with restricted catalogs.
 * Cached for 30 minutes, shared by all users.
 * 
 * @return array Product IDs with restricted catalogs
 */
function pam_get_all_restricted_products_cached() {
    $cache_key = 'pam_all_restricted_products';
    
    // Try cache first
    $cached = get_transient( $cache_key );
    if ( $cached !== false ) {
        pam_log( 'Restricted products cache HIT - ' . count( $cached ) . ' products' );
        return $cached;
    }
    
    pam_log( 'Restricted products cache MISS - rebuilding' );
    
    $restricted_catalogs = pam_get_restricted_catalogs();
    
    if ( empty( $restricted_catalogs ) ) {
        set_transient( $cache_key, [], 30 * MINUTE_IN_SECONDS );
        return [];
    }
    
    // Get all products with restricted catalogs
    $GLOBALS['pam_building_cache'] = true;
    $all_products = wc_get_products([
        'limit' => -1,
        'return' => 'ids',
        'status' => 'publish',
    ]);
    unset( $GLOBALS['pam_building_cache'] );
    
    $restricted_products = [];
    foreach ( $all_products as $product_id ) {
        $product_catalog = get_field( 'site_catalog', $product_id );
        if ( $product_catalog ) {
            $catalogs = is_array( $product_catalog ) ? $product_catalog : array( $product_catalog );
            foreach ( $catalogs as $catalog ) {
                if ( in_array( $catalog, $restricted_catalogs, true ) ) {
                    $restricted_products[] = $product_id;
                    break;
                }
            }
        }
    }
    
    // Cache for 30 minutes
    set_transient( $cache_key, $restricted_products, 30 * MINUTE_IN_SECONDS );
    pam_log( 'Restricted products cache SAVED - ' . count( $restricted_products ) . ' products' );
    
    return $restricted_products;
}

/**
 * Clear cached blocked products for user
 * 
 * @param int|null $user_id User ID (null = guest)
 */
function pam_clear_blocked_products_cache( $user_id = null ) {
    if ( $user_id ) {
        delete_transient( 'pam_hidden_products_' . $user_id );
        pam_log( 'Cleared cache for user ' . $user_id );
    } else {
        delete_transient( 'pam_hidden_products_guest' );
        pam_log( 'Cleared cache for guests' );
    }
    
    // Also clear the shared "all restricted products" cache used by sliders
    delete_transient( 'pam_all_restricted_products' );
    pam_log( 'Cleared all restricted products cache' );
}

/**
 * Clear Product Slider Pro transients
 * 
 * This function is available for manual use but not called automatically.
 * Sliders now work with their natural cache since they never show restricted products to anyone.
 */
function pam_clear_slider_transients() {
    global $wpdb;
    
    // Delete all slider transients
    $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%_transient_spwps_%'" );
    $wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE '%_transient_timeout_spwps_%'" );
    
    pam_log( 'Manually cleared all slider transients' );
}

// ============================================================================
// SLIDER BEHAVIOR
// ============================================================================

/**
 * Simplified Slider Approach (v2.8.0+)
 * 
 * Sliders NEVER show restricted products - even to authorized users.
 * This simplifies caching and eliminates cross-user contamination issues.
 * 
 * - Slider cache works normally (good performance)
 * - wc_get_products() filter excludes ALL restricted products for non-admins
 * - Authorized users see their restricted products on shop/search/FiboSearch (not sliders)
 * - One shared slider cache for all users (safe because no restricted products shown)
 */

/**
 * Clear cache on user login
 * 
 * @param string $user_login User login name
 * @param WP_User $user User object
 */
function pam_clear_user_cache_on_login( $user_login, $user ) {
    pam_clear_blocked_products_cache( $user->ID );
}

/**
 * Clear cache on user logout
 */
function pam_clear_user_cache_on_logout() {
    pam_clear_blocked_products_cache( get_current_user_id() );
}

/**
 * Clear cache when user roles change
 * 
 * @param int $user_id User ID
 * @param string $role New role
 * @param array $old_roles Previous roles
 */
function pam_clear_user_cache_on_role_change( $user_id, $role, $old_roles ) {
    pam_clear_blocked_products_cache( $user_id );
}

/**
 * Clear cache when role is added to user
 * 
 * @param int $user_id User ID
 * @param string $role Role that was added
 */
function pam_clear_user_cache_on_role_add( $user_id, $role ) {
    pam_clear_blocked_products_cache( $user_id );
    pam_log( 'Cache cleared for user ' . $user_id . ' (role added: ' . $role . ')' );
}

/**
 * Clear cache when role is removed from user
 * 
 * @param int $user_id User ID
 * @param string $role Role that was removed
 */
function pam_clear_user_cache_on_role_remove( $user_id, $role ) {
    pam_clear_blocked_products_cache( $user_id );
    pam_log( 'Cache cleared for user ' . $user_id . ' (role removed: ' . $role . ')' );
}

// ============================================================================
// PRODUCT RESTRICTION CHECKS
// ============================================================================

/**
 * Check if product is restricted (has restricted site_catalog ACF field set)
 * 
 * NOTE: Only catalogs in pam_get_restricted_catalogs() are restricted.
 * HP_catalog and DCG_catalog are PUBLIC.
 * 
 * @param int|WC_Product $product Product ID or object
 * @return bool True if product is restricted
 */
function pam_is_restricted_product( $product ) {
    $product_id = $product instanceof WC_Product ? $product->get_id() : (int) $product;
    
    // Check if ACF function exists
    if ( ! function_exists( 'get_field' ) ) {
        pam_log( 'ACF not loaded - treating product ' . $product_id . ' as unrestricted' );
        return false;
    }
    
    $catalogs = get_field( 'site_catalog', $product_id );
    if ( empty( $catalogs ) ) {
        pam_log( 'Product ' . $product_id . ' has no catalogs - unrestricted' );
        return false;
    }
    
    // Get restricted catalogs from centralized function
    $restricted_catalogs = pam_get_restricted_catalogs();
    
    // Check if product has any restricted catalog
    foreach ( (array) $catalogs as $catalog ) {
        if ( in_array( $catalog, $restricted_catalogs, true ) ) {
            pam_log( 'Product ' . $product_id . ' is RESTRICTED by catalog: ' . $catalog );
        return true;
    }
    }
    
    pam_log( 'Product ' . $product_id . ' has PUBLIC catalogs only: ' . implode( ', ', (array) $catalogs ) );
    return false;
}

/**
 * Get required roles for a product based on its site_catalog ACF field
 * 
 * NOTE: Only returns roles for RESTRICTED catalogs (Vimergy).
 * HP_catalog and DCG_catalog are public, so they don't require any roles.
 * 
 * @param int|WC_Product $product Product ID or object
 * @return array Array of required role slugs (e.g., ['access-vimergy-user'])
 */
function pam_get_required_roles( $product ) {
    $product_id = $product instanceof WC_Product ? $product->get_id() : (int) $product;
    
    if ( ! function_exists( 'get_field' ) ) {
        return [];
    }
    
    $catalogs = get_field( 'site_catalog', $product_id );
    if ( empty( $catalogs ) ) {
        return [];
    }
    
    // Get restricted catalogs from centralized function
    $restricted_catalogs = pam_get_restricted_catalogs();
    
    $roles = [];
    foreach ( (array) $catalogs as $catalog ) {
        // Only add roles for restricted catalogs
        if ( ! in_array( $catalog, $restricted_catalogs, true ) ) {
            continue; // Skip public catalogs
        }
        
        // Map catalog to role: "Vimergy_catalog" → "access-vimergy-user"
        $brand = strtolower( str_replace( '_catalog', '', $catalog ) );
        $roles[] = 'access-' . $brand . '-user';
    }
    
    pam_log( 'Product ' . $product_id . ' required roles: ' . ( empty( $roles ) ? 'none (public)' : implode( ', ', $roles ) ) );
    
    return $roles;
}

/**
 * Check if user can view a product
 * 
 * @param int|WC_Product $product Product ID or object
 * @param int|null $user_id User ID (defaults to current user)
 * @return bool True if user can view the product
 */
function pam_user_can_view( $product, $user_id = null ) {
    $contract = pam_get_product_access_contract( $product, $user_id );

    if ( PAM_ACCESS_DENY === $contract['status'] ) {
        pam_log( 'Product ' . $contract['product_id'] . ' access denied: ' . $contract['reason'] );
        return false;
    }

    pam_log( 'Product ' . $contract['product_id'] . ' access ' . $contract['status'] . ': ' . $contract['reason'] );
    return true;
}

// ============================================================================
// PRODUCT VISIBILITY FILTERS (Reveal to Authorized)
// ============================================================================

/**
 * Reveal product to authorized users
 * 
 * @param bool $visible Current visibility
 * @param int $product_id Product ID
 * @return bool Modified visibility
 */
function pam_reveal_product( $visible, $product_id ) {
    $contract = pam_get_product_access_contract( $product_id );

    // If restricted and allowed, REVEAL it (override hidden status).
    if ( PAM_ACCESS_ALLOW === $contract['status'] && ! empty( $contract['is_restricted'] ) ) {
        pam_log( 'Revealing restricted product ' . $product_id . ' to authorized user' );
        return true;
    }

    if ( PAM_ACCESS_DENY === $contract['status'] ) {
        pam_log( 'Keeping product ' . $product_id . ' hidden from unauthorized user' );
        return false;
    } elseif ( PAM_ACCESS_UNKNOWN === $contract['status'] ) {
        pam_log( 'Product ' . $product_id . ' access unknown; preserving Woo visibility default' );
    }

    // Otherwise keep Woo default. Unknown is fail-soft and does not reveal.
    return $visible;
}

/**
 * Reveal variation to authorized users
 * 
 * @param bool $visible Current visibility
 * @param int $variation_id Variation ID
 * @param int $product_id Parent product ID
 * @param WC_Product_Variation $variation Variation object
 * @return bool Modified visibility
 */
function pam_reveal_variation( $visible, $variation_id, $product_id, $variation ) {
    $contract = pam_get_product_access_contract( $product_id );
    return $visible && PAM_ACCESS_DENY !== $contract['status'];
}

/**
 * Allow purchase for authorized users
 * 
 * @param bool $purchasable Current purchasable status
 * @param WC_Product $product Product object
 * @return bool Modified purchasable status
 */
function pam_allow_purchase( $purchasable, $product ) {
    $contract = pam_get_product_access_contract( $product );
    if ( PAM_ACCESS_DENY === $contract['status'] ) {
        return false;
    }

    return $purchasable;
}

/**
 * Protect single product page access
 * Returns 404 for restricted products that user can't view
 */
function pam_protect_single_product() {
    if ( ! is_product() ) {
        return;
    }

    $product_id = get_queried_object_id();
    if ( ! pam_user_can_view( $product_id ) ) {
        pam_log( 'Blocking single product page access for product ' . $product_id );
        
        global $wp_query;
        $wp_query->set_404();
        status_header( 404 );
        nocache_headers();

        $template = locate_template( array( 'woocommerce/404.php', '404.php' ) );
        if ( $template ) {
            include $template;
        } else {
            wp_die( esc_html__( 'This product is not available.', 'woocommerce' ), '', array( 'response' => 404 ) );
        }
        exit;
    }
}

/**
 * Keep restricted products out of the Yoast XML sitemap.
 *
 * Guests (and search engines) get a 404 on these pages, so listing them
 * only produces "submitted URL not found" errors in Search Console and Bing.
 * Fail-soft: on any problem the original list is returned unchanged.
 *
 * @param array $ids Post IDs Yoast already excludes
 * @return array Post IDs to exclude
 */
function pam_exclude_restricted_from_sitemap( $ids ) {
    $ids = is_array( $ids ) ? $ids : array();
    if ( ! function_exists( 'pam_get_all_restricted_products_cached' ) ) {
        return $ids;
    }
    $restricted = pam_get_all_restricted_products_cached();
    if ( empty( $restricted ) || ! is_array( $restricted ) ) {
        return $ids;
    }
    return array_values( array_unique( array_map( 'intval', array_merge( $ids, $restricted ) ) ) );
}

// ============================================================================
// QUERY FILTERING (Reveal Restricted Products to Authorized Users)
// ============================================================================

/**
 * Modify WP_Query to reveal restricted products to authorized users
 * 
 * @param WP_Query $query WordPress query object
 */
function pam_modify_query( $query ) {
    // ONLY modify the main query - never touch secondary queries
    if ( ! $query->is_main_query() ) {
        return;
    }
    
    // Skip for admins
    if ( current_user_can( 'manage_woocommerce' ) ) {
        return;
    }
    
    // ONLY apply to shop/archive pages OR product search results
    $should_filter = false;
    
    // 1. Shop and product archive pages
    if ( $query->is_shop() || $query->is_product_taxonomy() ) {
        $should_filter = true;
    }
    
    // 2. Product search results ONLY (must have post_type=product in URL)
    if ( isset( $_GET['post_type'] ) && $_GET['post_type'] === 'product' && ! empty( $_GET['s'] ) ) {
        $should_filter = true;
    }
    
    // Don't filter anything else
    if ( ! $should_filter ) {
        return;
    }
    
    // Get blocked products from cache (fast!)
    $blocked_products = pam_get_blocked_products_cached();
    
    if ( empty( $blocked_products ) ) {
        return;
    }
    
    // Exclude blocked products using post__not_in (fastest method)
    $query->set( 'post__not_in', $blocked_products );
}

/**
 * Filter FiboSearch's post__in array to remove blocked products
 * Runs AFTER FiboSearch (priority 900002 > 900001)
 * 
 * @param WP_Query $query WordPress query object
 */
function pam_filter_fibosearch_post_in( $query ) {
    // Only run for main query
    if ( ! $query->is_main_query() ) {
        return;
    }
    
    // Skip for admins
    if ( current_user_can( 'manage_woocommerce' ) ) {
        return;
    }
    
    // Only process if FiboSearch has set post__in (they do this at priority 900001)
    $post_in = $query->get( 'post__in' );
    if ( empty( $post_in ) || ! is_array( $post_in ) ) {
        return;
    }
    
    // Check if this looks like a FiboSearch query (they set dgwt_wcas)
    if ( ! $query->get( 'dgwt_wcas' ) ) {
        return;
    }
    
    // Get blocked products from cache
    $blocked_products = pam_get_blocked_products_cached();
    
    if ( empty( $blocked_products ) ) {
        return;
    }
    
    // Filter out blocked products from FiboSearch's post__in array
    $filtered_post_in = array_diff( $post_in, $blocked_products );
    
    // If all products were blocked, set to -1 (WordPress convention for "no results")
    if ( empty( $filtered_post_in ) ) {
        $filtered_post_in = array( -1 );
    }
    
    // Update the query with filtered results
    $query->set( 'post__in', array_values( $filtered_post_in ) );
}

// ============================================================================
// FIBOSEARCH INTEGRATION
// ============================================================================

/**
 * NOTE: We do NOT exclude products from FiboSearch index
 * Because then authorized users couldn't search for them either!
 * 
 * Instead, we let FiboSearch index everything and filter via:
 * 1. Server-side filters for normal page loads
 * 2. Client-side JS for FiboSearch AJAX (SHORTINIT mode)
 */

// REMOVED: pam_filter_fibo_product() - unused function, not hooked anywhere

// ============================================================================
// UTILITY FUNCTIONS (Kept for Backward Compatibility)
// ============================================================================

/**
 * Check if current user has full access (admin/shop manager)
 * 
 * @return bool True if user can manage WooCommerce
 */
function pam_user_has_full_access() {
    return current_user_can( 'manage_woocommerce' );
}

/**
 * Get restricted product IDs (for current user)
 * 
 * @return array Array of product IDs that current user cannot view
 */
function pam_get_restricted_product_ids() {
    if ( pam_user_has_full_access() ) {
        pam_log( 'User has full access - returning empty restricted list' );
        return [];
    }
    
    // Set flag to prevent our wc_get_products filter from running during this call
    $GLOBALS['pam_building_cache'] = true;
    
    // Get all products with site_catalog ACF field set
    $all_products = wc_get_products([
        'limit' => -1,
        'return' => 'ids',
        'status' => 'publish',
    ]);
    
    // Clear flag
    unset( $GLOBALS['pam_building_cache'] );
    
    pam_log( 'Checking ' . count( $all_products ) . ' total products for restrictions' );
    
    $restricted = [];
    $restricted_count_by_catalog = [];
    
    foreach ( $all_products as $product_id ) {
        if ( ! pam_user_can_view( $product_id ) ) {
            $restricted[] = $product_id;
            
            // Debug: Count by catalog
            if ( function_exists( 'get_field' ) ) {
                $catalogs = get_field( 'site_catalog', $product_id );
                if ( $catalogs ) {
                    foreach ( (array) $catalogs as $catalog ) {
                        if ( ! isset( $restricted_count_by_catalog[ $catalog ] ) ) {
                            $restricted_count_by_catalog[ $catalog ] = 0;
                        }
                        $restricted_count_by_catalog[ $catalog ]++;
                    }
                }
            }
        }
    }
    
    pam_log( 'Found ' . count( $restricted ) . ' restricted products. By catalog: ' . print_r( $restricted_count_by_catalog, true ) );
    
    return $restricted;
}

// ============================================================================
// FIBOSEARCH CLIENT-SIDE FILTERING (For SHORTINIT Mode)
// ============================================================================

// REMOVED: pam_filter_fibosearch_results() and pam_exclude_from_fibosearch()
// These hooks never fired for FiboSearch search results page.
//
// REASON: FiboSearch uses pre_get_posts at priority 900001 to set post__in,
// not the dgwt/wcas/tnt/search_results/products filter we tried to use.
//
// REPLACEMENT: pam_filter_fibosearch_post_in() at priority 900002 (see above)
// filters the post__in array AFTER FiboSearch sets it.

/**
 * Enqueue FiboSearch filtering script
 * 
 * Lightweight client-side filter that uses cached blocked products endpoint.
 * Required because FiboSearch runs in SHORTINIT mode (plugins don't load).
 */
function pam_enqueue_fibo_filter_script() {
    // Only skip for admins - they should see all products
    if ( current_user_can( 'manage_woocommerce' ) ) {
        pam_log( 'FiboSearch filter NOT enqueued - user is admin' );
        return;
    }
    
    // Enqueue for ALL other users (guests and authorized users)
    // The filter will hide products based on what THIS specific user cannot see
    wp_enqueue_script(
        'pam-fibosearch-filter',
        plugins_url( 'pam-fibosearch-filter.js', __FILE__ ),
        array( 'jquery' ),
        PAM_VERSION,
        true
    );
    
    wp_localize_script( 'pam-fibosearch-filter', 'pamFiboFilter', array(
        'ajaxUrl' => admin_url( 'admin-ajax.php' )
    ) );
    
    pam_log( 'FiboSearch filter script enqueued v' . PAM_VERSION );
}

/**
 * AJAX handler: Get blocked products for THIS specific user
 * 
 * Returns products that THIS user cannot see (user-specific filtering).
 * - Guest: Returns all restricted products
 * - User with access-vimergy-user: Returns all restricted products EXCEPT Vimergy
 * - Admin: Returns empty (admins see everything, but shouldn't call this)
 */
function pam_ajax_get_restricted_data() {
    // Clean output buffer to prevent PHP notices from breaking JSON
    while ( ob_get_level() > 0 ) {
        ob_end_clean();
    }
    ob_start();
    
    // Get blocked products for THIS specific user (uses cache)
    $user_id = get_current_user_id();
    $blocked_product_ids = pam_get_blocked_products_cached( $user_id );
    
    // Get URLs for blocked products
    $blocked_product_urls = [];
    foreach ( $blocked_product_ids as $product_id ) {
        $blocked_product_urls[] = get_permalink( $product_id );
    }
    
    // Get brand names for blocked products
    $blocked_brands = [];
    $restricted_catalogs = pam_get_restricted_catalogs();
    
    foreach ( $blocked_product_ids as $product_id ) {
        $product_catalog = get_field( 'site_catalog', $product_id );
        if ( $product_catalog ) {
            $catalogs = is_array( $product_catalog ) ? $product_catalog : array( $product_catalog );
            foreach ( $catalogs as $catalog ) {
                if ( in_array( $catalog, $restricted_catalogs, true ) ) {
                    // "Vimergy_catalog" → "Vimergy"
                    $brand = str_replace( '_catalog', '', $catalog );
                    if ( ! in_array( $brand, $blocked_brands, true ) ) {
                        $blocked_brands[] = $brand;
                    }
                }
            }
        }
    }
    
    pam_log( 'AJAX: Returning ' . count( $blocked_product_ids ) . ' blocked products for user ' . $user_id . ', ' . count( $blocked_brands ) . ' brands' );
    
    // Clean any output before sending JSON
    ob_end_clean();
    
    wp_send_json_success( array(
        'products' => $blocked_product_ids,
        'product_urls' => $blocked_product_urls,
        'brands' => $blocked_brands,
    ) );
    exit;
}

/**
 * Get restricted brand names for current user
 * 
 * @return array Array of brand names that current user cannot see
 */
function pam_get_restricted_brand_names() {
    if ( pam_user_has_full_access() ) {
        return [];
    }
    
    // Get restricted catalogs from centralized function
    $restricted_catalogs_list = pam_get_restricted_catalogs();
    
    // Get user's accessible catalogs
    $accessible_catalogs = [];
    if ( is_user_logged_in() ) {
        $user = wp_get_current_user();
        foreach ( $user->roles as $role ) {
            if ( strpos( $role, 'access-' ) === 0 ) {
                // Convert role to catalog
                // "access-vimergy-user" → "Vimergy_catalog"
                $brand = str_replace( array( 'access-', '-user' ), '', $role );
                $accessible_catalogs[] = ucfirst( $brand ) . '_catalog';
            }
        }
    }
    
    // Get restricted catalogs (ones user can't access)
    // Only consider catalogs that are actually restricted (not HP/DCG)
    $restricted_catalogs = array_diff( $restricted_catalogs_list, $accessible_catalogs );
    
    // Convert to brand names for display filtering
    $restricted_brands = [];
    foreach ( $restricted_catalogs as $catalog ) {
        // "Vimergy_catalog" → "Vimergy"
        $brand = str_replace( '_catalog', '', $catalog );
        $restricted_brands[] = $brand;
    }
    
    return $restricted_brands;
}

/**
 * Filter wc_get_products() queries to exclude restricted products
 * 
 * Universal filter that catches ALL uses of wc_get_products() across plugins/themes.
 * This includes: Product sliders, related products, upsells, widgets, custom queries.
 * 
 * @param array $wp_query_args Query arguments for WP_Query
 * @param array $query_vars Query variables passed to wc_get_products()
 * @return array Modified query arguments with post__not_in exclusion
 */
function pam_filter_wc_get_products( $wp_query_args, $query_vars ) {
    // Skip for admins - they see everything
    if ( current_user_can( 'manage_woocommerce' ) ) {
        return $wp_query_args;
    }
    
    // Prevent infinite recursion: Skip if we're inside this function already
    if ( ! empty( $GLOBALS['pam_building_cache'] ) ) {
        return $wp_query_args;
    }
    
    // For sliders: ALWAYS exclude ALL restricted products (even from authorized users)
    // Use cached list for performance (30-minute cache, same as shop/search)
    $all_restricted_products = pam_get_all_restricted_products_cached();
    
    if ( empty( $all_restricted_products ) ) {
        return $wp_query_args;
    }
    
    // Add exclusion to query arguments
    if ( isset( $wp_query_args['post__not_in'] ) ) {
        $wp_query_args['post__not_in'] = array_unique( 
            array_merge( 
                (array) $wp_query_args['post__not_in'], 
                $all_restricted_products 
            ) 
        );
    } else {
        $wp_query_args['post__not_in'] = $all_restricted_products;
    }
    
    pam_log( 'wc_get_products(): Applied exclusion of ' . count( $all_restricted_products ) . ' restricted products' );
    
    return $wp_query_args;
}
