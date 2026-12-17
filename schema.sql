CREATE TABLE `admin_custom_roles` (
 `role` varchar(40) NOT NULL,
 `created_by_admin_id` bigint(20) unsigned NOT NULL,
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `admin_profile_pictures` (
 `admin_user_id` bigint(20) unsigned NOT NULL,
 `image_path` varchar(255) NOT NULL,
 `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
 PRIMARY KEY (`admin_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `admin_role_permission_settings` (
 `role` varchar(40) NOT NULL,
 `configured_at` datetime NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`role`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `admin_role_tab_permissions` (
 `role` varchar(40) NOT NULL,
 `tab_key` varchar(40) NOT NULL,
 PRIMARY KEY (`role`,`tab_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `admin_users` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `admin_name` varchar(180) NOT NULL,
 `email` varchar(191) NOT NULL,
 `phone` varchar(40) NOT NULL DEFAULT '',
 `password` varchar(255) NOT NULL,
 `role` varchar(40) NOT NULL,
 `verify_status` tinyint(1) NOT NULL DEFAULT 1,
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`id`),
 UNIQUE KEY `uq_admin_users_email` (`email`)
) ENGINE=InnoDB AUTO_INCREMENT=84 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `admin_user_permission_settings` (
 `admin_user_id` bigint(20) unsigned NOT NULL,
 `custom_access` tinyint(1) NOT NULL DEFAULT 1,
 PRIMARY KEY (`admin_user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `admin_user_tab_permissions` (
 `admin_user_id` bigint(20) unsigned NOT NULL,
 `tab_key` varchar(40) NOT NULL,
 PRIMARY KEY (`admin_user_id`,`tab_key`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `auth` (
 `id` tinyint(3) unsigned NOT NULL,
 `smtp_host` varchar(255) NOT NULL DEFAULT 'smtp.gmail.com',
 `smtp_port` smallint(5) unsigned NOT NULL DEFAULT 587,
 `smtp_encryption` varchar(8) NOT NULL DEFAULT 'tls',
 `smtp_user` varchar(191) NOT NULL DEFAULT '',
 `smtp_pass` text DEFAULT NULL,
 `smtp_from` varchar(191) NOT NULL DEFAULT '',
 `smtp_name` varchar(120) NOT NULL DEFAULT 'AmarShop',
 `updated_by_admin_id` bigint(20) unsigned DEFAULT NULL,
 `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
 PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `cart` (
 `id` int(11) NOT NULL AUTO_INCREMENT,
 `user_id` int(11) NOT NULL,
 `product_id` int(11) NOT NULL,
 `product_code` varchar(91) NOT NULL,
 `size` varchar(50) DEFAULT NULL,
 `color` varchar(100) DEFAULT NULL,
 `quantity` int(11) NOT NULL DEFAULT 1,
 `created_at` datetime DEFAULT NULL,
 `updated_at` timestamp NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=56 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `cash_collectors` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `name` varchar(180) NOT NULL,
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
 PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `categories` (
 `id` int(11) NOT NULL AUTO_INCREMENT,
 `name` varchar(100) NOT NULL,
 `category_photo` varchar(255) DEFAULT NULL,
 `is_default` tinyint(1) NOT NULL DEFAULT 0,
 `sub_category` varchar(255) DEFAULT NULL,
 `collection_slug` varchar(255) NOT NULL DEFAULT '',
 `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=12 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `collections` (
 `id` int(11) NOT NULL AUTO_INCREMENT,
 `title` varchar(255) DEFAULT NULL,
 `slug` varchar(255) DEFAULT NULL,
 `badge` varchar(100) DEFAULT NULL,
 `badge_bg` varchar(50) DEFAULT 'bg-danger',
 `percentage_bg` varchar(50) DEFAULT 'bg-dark',
 `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `deliveryman` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `customar_name` varchar(180) NOT NULL,
 `phone` varchar(40) NOT NULL DEFAULT '',
 `email` varchar(191) DEFAULT NULL,
 `login_password` varchar(255) DEFAULT NULL,
 `status` varchar(20) NOT NULL DEFAULT 'active',
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`id`),
 KEY `idx_deliveryman_status` (`status`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `delivery_bags` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `bag_code` varchar(40) NOT NULL,
 `bag_name` varchar(120) NOT NULL,
 `zone` varchar(180) NOT NULL DEFAULT '',
 `order_quantity` int(10) unsigned NOT NULL DEFAULT 0,
 `deliveryman_id` bigint(20) unsigned DEFAULT NULL,
 `notes` text DEFAULT NULL,
 `status` varchar(20) NOT NULL DEFAULT 'open',
 `return_submitted` tinyint(1) NOT NULL DEFAULT 0,
 `created_by_admin_id` bigint(20) unsigned NOT NULL,
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
 `closed_at` datetime DEFAULT NULL,
 PRIMARY KEY (`id`),
 UNIQUE KEY `uq_delivery_bags_code` (`bag_code`),
 KEY `idx_delivery_bags_deliveryman` (`deliveryman_id`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `delivery_bag_cash_collections` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `bag_id` bigint(20) unsigned NOT NULL,
 `deliveryman_id` bigint(20) unsigned NOT NULL,
 `collector_id` bigint(20) unsigned DEFAULT NULL,
 `collector_name` varchar(180) DEFAULT NULL,
 `submitted_amount` decimal(12,2) NOT NULL,
 `status` varchar(20) NOT NULL DEFAULT 'pending',
 `rider_note` text DEFAULT NULL,
 `manager_note` text DEFAULT NULL,
 `submitted_at` datetime NOT NULL DEFAULT current_timestamp(),
 `reviewed_by_admin_id` bigint(20) unsigned DEFAULT NULL,
 `reviewed_at` datetime DEFAULT NULL,
 PRIMARY KEY (`id`),
 KEY `idx_bag_cash_status` (`status`,`submitted_at`),
 KEY `idx_bag_cash_deliveryman` (`deliveryman_id`,`bag_id`,`id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `due_payments` (
 `id` int(11) NOT NULL AUTO_INCREMENT,
 `sale_id` int(11) NOT NULL,
 `customer_name` varchar(150) NOT NULL,
 `customer_phone` varchar(30) DEFAULT NULL,
 `paid_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
 `note` varchar(255) DEFAULT NULL,
 `created_by` int(11) DEFAULT NULL,
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`id`),
 KEY `sale_id` (`sale_id`),
 CONSTRAINT `fk_due_payments_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `inventory_movements` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `product_id` bigint(20) unsigned NOT NULL,
 `movement_type` varchar(24) NOT NULL,
 `quantity` int(11) NOT NULL,
 `stock_before` int(11) NOT NULL,
 `stock_after` int(11) NOT NULL,
 `reference_type` varchar(24) NOT NULL,
 `reference_id` bigint(20) unsigned NOT NULL,
 `note` varchar(500) DEFAULT NULL,
 `admin_user_id` bigint(20) unsigned NOT NULL,
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`id`),
 KEY `idx_inventory_movements_product` (`product_id`,`created_at`),
 KEY `idx_inventory_movements_reference` (`reference_type`,`reference_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `offline_pos_installation` (
 `id` tinyint(3) unsigned NOT NULL,
 `is_complete` tinyint(1) NOT NULL DEFAULT 0,
 PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `offline_pos_sales` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `receipt_no` varchar(40) NOT NULL,
 `cashier_id` bigint(20) unsigned NOT NULL,
 `customer_name` varchar(180) NOT NULL DEFAULT '',
 `customer_phone` varchar(40) NOT NULL DEFAULT '',
 `subtotal` decimal(12,2) NOT NULL,
 `discount_amount` decimal(12,2) NOT NULL DEFAULT 0.00,
 `grand_total` decimal(12,2) NOT NULL,
 `cash_received` decimal(12,2) NOT NULL,
 `change_amount` decimal(12,2) NOT NULL DEFAULT 0.00,
 `payment_method` varchar(20) NOT NULL DEFAULT 'cash',
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`id`),
 UNIQUE KEY `uq_offline_pos_receipt` (`receipt_no`),
 KEY `idx_offline_pos_sales_date` (`created_at`),
 KEY `idx_offline_pos_sales_cashier` (`cashier_id`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `offline_pos_sale_items` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `sale_id` bigint(20) unsigned NOT NULL,
 `product_id` bigint(20) unsigned NOT NULL,
 `product_code` varchar(50) NOT NULL DEFAULT '',
 `product_name` varchar(255) NOT NULL,
 `size` varchar(100) NOT NULL DEFAULT '',
 `quantity` int(10) unsigned NOT NULL,
 `unit_price` decimal(12,2) NOT NULL,
 `line_total` decimal(12,2) NOT NULL,
 PRIMARY KEY (`id`),
 KEY `idx_offline_pos_sale_items_sale` (`sale_id`,`id`),
 KEY `idx_offline_pos_sale_items_product` (`product_id`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `offline_pos_users` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `full_name` varchar(180) NOT NULL,
 `username` varchar(80) NOT NULL,
 `password_hash` varchar(255) NOT NULL,
 `role` varchar(20) NOT NULL DEFAULT 'cashier',
 `is_active` tinyint(1) NOT NULL DEFAULT 1,
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 `admin_user_id` bigint(20) unsigned DEFAULT NULL,
 PRIMARY KEY (`id`),
 UNIQUE KEY `uq_offline_pos_username` (`username`),
 UNIQUE KEY `uq_offline_pos_admin_user` (`admin_user_id`),
 KEY `idx_offline_pos_users_active` (`is_active`,`role`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `orders` (
 `id` int(11) NOT NULL AUTO_INCREMENT,
 `order_number` varchar(50) NOT NULL,
 `user_id` int(11) NOT NULL,
 `reseller_id` bigint(20) unsigned DEFAULT NULL,
 `fullname` varchar(150) NOT NULL,
 `phone` varchar(20) NOT NULL,
 `email` varchar(100) DEFAULT NULL,
 `address` text NOT NULL,
 `shipping_area` int(11) NOT NULL,
 `subtotal` decimal(10,2) NOT NULL,
 `shipping_charge` decimal(10,2) NOT NULL,
 `grand_total` decimal(10,2) NOT NULL,
 `payment_method` varchar(50) DEFAULT 'COD',
 `order_status` varchar(50) DEFAULT 'Pending',
 `created_at` datetime DEFAULT current_timestamp(),
 PRIMARY KEY (`id`),
 UNIQUE KEY `order_number` (`order_number`),
 KEY `idx_orders_reseller` (`reseller_id`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=125 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `order_delivery_assignments` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `order_id` bigint(20) unsigned NOT NULL,
 `deliveryman_id` bigint(20) unsigned DEFAULT NULL,
 `delivery_type` varchar(20) NOT NULL,
 `provider_name` varchar(120) NOT NULL,
 `contact_name` varchar(120) NOT NULL DEFAULT '',
 `contact_phone` varchar(40) NOT NULL DEFAULT '',
 `tracking_number` varchar(120) NOT NULL DEFAULT '',
 `notes` text DEFAULT NULL,
 `assigned_at` datetime NOT NULL DEFAULT current_timestamp(),
 `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
 PRIMARY KEY (`id`),
 UNIQUE KEY `uq_order_delivery_assignment` (`order_id`)
) ENGINE=InnoDB AUTO_INCREMENT=12 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `order_issues` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `order_id` bigint(20) unsigned NOT NULL,
 `user_id` bigint(20) unsigned NOT NULL,
 `created_by_admin_id` bigint(20) unsigned DEFAULT NULL,
 `issue_type` varchar(24) NOT NULL,
 `shipment_number` varchar(32) DEFAULT NULL,
 `shipment_status` varchar(20) NOT NULL DEFAULT 'pending',
 `message` text NOT NULL,
 `status` varchar(20) NOT NULL DEFAULT 'pending',
 `admin_note` text DEFAULT NULL,
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 `resolved_at` datetime DEFAULT NULL,
 PRIMARY KEY (`id`),
 KEY `idx_order_issues_status_created` (`status`,`created_at`),
 KEY `idx_order_issues_order` (`order_id`,`user_id`)
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `order_issue_delivery_assignments` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `issue_id` bigint(20) unsigned NOT NULL,
 `deliveryman_id` bigint(20) unsigned DEFAULT NULL,
 `delivery_type` varchar(20) NOT NULL,
 `provider_name` varchar(120) NOT NULL,
 `contact_name` varchar(120) NOT NULL DEFAULT '',
 `contact_phone` varchar(40) NOT NULL DEFAULT '',
 `tracking_number` varchar(120) NOT NULL DEFAULT '',
 `notes` text DEFAULT NULL,
 `assigned_at` datetime NOT NULL DEFAULT current_timestamp(),
 `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
 PRIMARY KEY (`id`),
 UNIQUE KEY `uq_order_issue_delivery_assignment` (`issue_id`)
) ENGINE=InnoDB AUTO_INCREMENT=6 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `order_issue_items` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `issue_id` bigint(20) unsigned NOT NULL,
 `direction` varchar(8) NOT NULL,
 `source_order_item_id` bigint(20) unsigned DEFAULT NULL,
 `product_id` bigint(20) unsigned DEFAULT NULL,
 `product_name` varchar(255) NOT NULL,
 `product_code` varchar(120) NOT NULL DEFAULT '',
 `size` varchar(100) NOT NULL DEFAULT '',
 `quantity` int(10) unsigned NOT NULL,
 PRIMARY KEY (`id`),
 KEY `idx_order_issue_items_issue` (`issue_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `order_issue_shipment_history` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `issue_id` bigint(20) unsigned NOT NULL,
 `shipment_status` varchar(20) NOT NULL,
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`id`),
 KEY `idx_order_issue_shipment_history` (`issue_id`,`created_at`,`id`)
) ENGINE=InnoDB AUTO_INCREMENT=11 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `order_items` (
 `id` int(11) NOT NULL AUTO_INCREMENT,
 `order_id` int(11) NOT NULL,
 `product_id` int(11) NOT NULL,
 `product_code` varchar(100) DEFAULT NULL,
 `size` varchar(50) DEFAULT NULL,
 `quantity` int(11) NOT NULL,
 `price` decimal(10,2) NOT NULL,
 `reseller_price` decimal(10,2) DEFAULT NULL,
 `total_price` decimal(10,2) NOT NULL,
 PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=141 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `order_number_sequences` (
 `id` tinyint(3) unsigned NOT NULL,
 `next_number` bigint(20) unsigned NOT NULL,
 PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `order_quantity` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `bag_id` bigint(20) unsigned NOT NULL,
 `shipment_type` varchar(12) NOT NULL,
 `order_id` bigint(20) unsigned DEFAULT NULL,
 `issue_id` bigint(20) unsigned DEFAULT NULL,
 `shipment_number` varchar(32) NOT NULL,
 `customer_name` varchar(180) NOT NULL DEFAULT '',
 `customer_phone` varchar(40) NOT NULL DEFAULT '',
 `address` text NOT NULL,
 `expected_cash` decimal(12,2) NOT NULL DEFAULT 0.00,
 `status` varchar(20) NOT NULL DEFAULT 'in_bag',
 `cash_received` decimal(12,2) DEFAULT NULL,
 `cash_receipt_no` varchar(40) DEFAULT NULL,
 `delivered_at` datetime DEFAULT NULL,
 `returned_at` datetime DEFAULT NULL,
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`id`),
 KEY `idx_order_quantity_bag` (`bag_id`,`status`),
 KEY `idx_order_quantity_order` (`order_id`,`status`),
 KEY `idx_order_quantity_issue` (`issue_id`,`status`)
) ENGINE=InnoDB AUTO_INCREMENT=8 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `order_requests` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `order_id` bigint(20) unsigned NOT NULL,
 `user_id` bigint(20) unsigned NOT NULL,
 `request_type` varchar(24) NOT NULL,
 `product_id` bigint(20) unsigned DEFAULT NULL,
 `size` varchar(100) NOT NULL DEFAULT '',
 `quantity` int(10) unsigned DEFAULT NULL,
 `message` text NOT NULL,
 `status` varchar(20) NOT NULL DEFAULT 'pending',
 `admin_note` text DEFAULT NULL,
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 `resolved_at` datetime DEFAULT NULL,
 PRIMARY KEY (`id`),
 KEY `idx_order_requests_status_created` (`status`,`created_at`),
 KEY `idx_order_requests_order` (`order_id`)
) ENGINE=InnoDB AUTO_INCREMENT=10 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `order_request_messages` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `request_id` bigint(20) unsigned NOT NULL,
 `sender_type` varchar(16) NOT NULL,
 `sender_id` bigint(20) unsigned NOT NULL,
 `message` text NOT NULL,
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`id`),
 KEY `idx_order_request_messages_request` (`request_id`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=9 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `order_status_history` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `order_id` bigint(20) unsigned NOT NULL,
 `status` varchar(32) NOT NULL,
 `admin_id` bigint(20) unsigned DEFAULT NULL,
 `admin_name` varchar(191) DEFAULT NULL,
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`id`),
 KEY `idx_order_status_history_order` (`order_id`,`created_at`,`id`)
) ENGINE=InnoDB AUTO_INCREMENT=419 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `products` (
 `id` int(11) NOT NULL AUTO_INCREMENT,
 `product_code` varchar(50) NOT NULL,
 `name` varchar(255) NOT NULL,
 `category_name` varchar(100) DEFAULT NULL,
 `purchase_price` decimal(10,2) NOT NULL,
 `reseller_markup_percent` decimal(5,2) DEFAULT NULL,
 `sell_markup_percent` decimal(5,2) DEFAULT NULL,
 `sell_price` decimal(10,2) NOT NULL,
 `reseller_price` decimal(10,2) DEFAULT NULL,
 `discount_percent` decimal(5,2) DEFAULT 0.00,
 `actual_price` decimal(10,2) GENERATED ALWAYS AS (`sell_price` - `sell_price` * `discount_percent` / 100) STORED,
 `description` text DEFAULT NULL,
 `size` varchar(100) DEFAULT NULL,
 `color` varchar(255) DEFAULT NULL,
 `collection_name` varchar(255) DEFAULT NULL,
 `stock` int(11) NOT NULL DEFAULT 0,
 `main_img` varchar(255) DEFAULT NULL,
 `side_img1` varchar(255) DEFAULT NULL,
 `side_img2` varchar(255) DEFAULT NULL,
 `side_img3` varchar(255) DEFAULT NULL,
 `side_img4` varchar(255) DEFAULT NULL,
 `side_img5` varchar(255) DEFAULT NULL,
 `created_by` int(11) DEFAULT NULL,
 `updated_by` int(11) DEFAULT NULL,
 `deleted_by` int(11) DEFAULT NULL,
 `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
 `updated_at` timestamp NULL DEFAULT NULL ON UPDATE current_timestamp(),
 `deleted_at` timestamp NULL DEFAULT NULL,
 `delete_reason` text DEFAULT NULL,
 PRIMARY KEY (`id`),
 UNIQUE KEY `product_code` (`product_code`)
) ENGINE=InnoDB AUTO_INCREMENT=42 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `product_log` (
 `id` int(10) unsigned NOT NULL AUTO_INCREMENT,
 `product_id` int(10) unsigned NOT NULL,
 `admin_id` int(10) unsigned DEFAULT NULL,
 `action` enum('create','stock add','sells','update','delete') NOT NULL,
 `old` text DEFAULT NULL,
 `new` text DEFAULT NULL,
 `action_at` timestamp NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`id`),
 KEY `idx_product_id` (`product_id`),
 KEY `idx_action` (`action`),
 KEY `idx_action_at` (`action_at`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `purchases` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `purchase_code` varchar(40) NOT NULL,
 `supplier_id` bigint(20) unsigned NOT NULL,
 `supplier_invoice` varchar(100) DEFAULT NULL,
 `purchase_date` date NOT NULL,
 `subtotal` decimal(12,2) NOT NULL DEFAULT 0.00,
 `discount_amount` decimal(12,2) NOT NULL DEFAULT 0.00,
 `extra_cost` decimal(12,2) NOT NULL DEFAULT 0.00,
 `total_amount` decimal(12,2) NOT NULL DEFAULT 0.00,
 `notes` text DEFAULT NULL,
 `created_by_admin_id` bigint(20) unsigned NOT NULL,
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`id`),
 UNIQUE KEY `uq_purchases_code` (`purchase_code`),
 KEY `idx_purchases_supplier_date` (`supplier_id`,`purchase_date`),
 KEY `idx_purchases_date` (`purchase_date`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `purchase_items` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `purchase_id` bigint(20) unsigned NOT NULL,
 `product_id` bigint(20) unsigned NOT NULL,
 `product_code` varchar(50) NOT NULL,
 `product_name` varchar(255) NOT NULL,
 `size` varchar(100) NOT NULL DEFAULT '',
 `quantity` int(10) unsigned NOT NULL,
 `returned_quantity` int(10) unsigned NOT NULL DEFAULT 0,
 `unit_cost` decimal(12,2) NOT NULL,
 `line_total` decimal(12,2) NOT NULL,
 PRIMARY KEY (`id`),
 KEY `idx_purchase_items_purchase` (`purchase_id`,`id`),
 KEY `idx_purchase_items_product` (`product_id`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `purchase_payments` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `purchase_id` bigint(20) unsigned NOT NULL,
 `amount` decimal(12,2) NOT NULL,
 `payment_method` varchar(30) NOT NULL,
 `reference_no` varchar(100) DEFAULT NULL,
 `note` varchar(500) DEFAULT NULL,
 `received_by_admin_id` bigint(20) unsigned NOT NULL,
 `paid_at` datetime NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`id`),
 KEY `idx_purchase_payments_purchase` (`purchase_id`,`paid_at`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `purchase_returns` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `return_code` varchar(40) NOT NULL,
 `purchase_id` bigint(20) unsigned NOT NULL,
 `total_amount` decimal(12,2) NOT NULL DEFAULT 0.00,
 `reason` varchar(500) DEFAULT NULL,
 `created_by_admin_id` bigint(20) unsigned NOT NULL,
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`id`),
 UNIQUE KEY `uq_purchase_returns_code` (`return_code`),
 KEY `idx_purchase_returns_purchase` (`purchase_id`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `purchase_return_items` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `return_id` bigint(20) unsigned NOT NULL,
 `purchase_item_id` bigint(20) unsigned NOT NULL,
 `product_id` bigint(20) unsigned NOT NULL,
 `quantity` int(10) unsigned NOT NULL,
 `unit_cost` decimal(12,2) NOT NULL,
 `line_total` decimal(12,2) NOT NULL,
 PRIMARY KEY (`id`),
 KEY `idx_purchase_return_items_return` (`return_id`,`id`),
 KEY `idx_purchase_return_items_purchase_item` (`purchase_item_id`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `reseller_accounts` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `name` varchar(180) NOT NULL,
 `phone` varchar(40) NOT NULL,
 `email` varchar(191) NOT NULL,
 `password_hash` varchar(255) NOT NULL,
 `referral_code` varchar(24) NOT NULL,
 `status` varchar(20) NOT NULL DEFAULT 'pending',
 `rejection_reason` text DEFAULT NULL,
 `reviewed_by_admin_id` bigint(20) unsigned DEFAULT NULL,
 `reviewed_at` datetime DEFAULT NULL,
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
 PRIMARY KEY (`id`),
 UNIQUE KEY `uq_reseller_email` (`email`),
 UNIQUE KEY `uq_reseller_phone` (`phone`),
 UNIQUE KEY `uq_reseller_referral` (`referral_code`),
 KEY `idx_reseller_status` (`status`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `reseller_commissions` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `reseller_id` bigint(20) unsigned NOT NULL,
 `order_id` bigint(20) unsigned NOT NULL,
 `order_amount` decimal(12,2) NOT NULL,
 `commission_amount` decimal(12,2) NOT NULL,
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`id`),
 UNIQUE KEY `uq_reseller_commission_order` (`order_id`),
 KEY `idx_reseller_commissions` (`reseller_id`,`created_at`)
) ENGINE=InnoDB AUTO_INCREMENT=2 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `sales` (
 `id` int(11) NOT NULL AUTO_INCREMENT,
 `invoice_no` varchar(50) NOT NULL,
 `customer_name` varchar(150) DEFAULT 'Walk-in Customer',
 `customer_phone` varchar(30) DEFAULT NULL,
 `sub_total` decimal(10,2) NOT NULL DEFAULT 0.00,
 `discount_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
 `grand_total` decimal(10,2) NOT NULL DEFAULT 0.00,
 `paid_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
 `due_amount` decimal(10,2) NOT NULL DEFAULT 0.00,
 `note` text DEFAULT NULL,
 `created_by` int(11) DEFAULT NULL,
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`id`),
 UNIQUE KEY `invoice_no` (`invoice_no`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `sale_items` (
 `id` int(11) NOT NULL AUTO_INCREMENT,
 `sale_id` int(11) NOT NULL,
 `product_id` int(11) NOT NULL,
 `product_code` varchar(100) NOT NULL,
 `product_name` varchar(255) NOT NULL,
 `purchase_price` decimal(10,2) NOT NULL DEFAULT 0.00,
 `sell_price` decimal(10,2) NOT NULL DEFAULT 0.00,
 `quantity` int(11) NOT NULL DEFAULT 1,
 `total_price` decimal(10,2) NOT NULL DEFAULT 0.00,
 PRIMARY KEY (`id`),
 KEY `sale_id` (`sale_id`),
 CONSTRAINT `fk_sale_items_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB AUTO_INCREMENT=5 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `sales_returns` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `return_code` varchar(40) NOT NULL,
 `sale_id` int(11) NOT NULL,
 `total_amount` decimal(12,2) NOT NULL DEFAULT 0.00,
 `refunded_amount` decimal(12,2) NOT NULL DEFAULT 0.00,
 `reason` varchar(500) DEFAULT NULL,
 `created_by_admin_id` bigint(20) unsigned NOT NULL,
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`id`),
 UNIQUE KEY `uq_sales_returns_code` (`return_code`),
 KEY `idx_sales_returns_sale` (`sale_id`,`created_at`),
 CONSTRAINT `fk_sales_returns_sale` FOREIGN KEY (`sale_id`) REFERENCES `sales` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `sales_return_items` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `return_id` bigint(20) unsigned NOT NULL,
 `sale_item_id` int(11) NOT NULL,
 `product_id` int(11) NOT NULL DEFAULT 0,
 `quantity` int(10) unsigned NOT NULL,
 `unit_price` decimal(12,2) NOT NULL,
 `line_total` decimal(12,2) NOT NULL,
 PRIMARY KEY (`id`),
 KEY `idx_sales_return_items_return` (`return_id`,`id`),
 KEY `idx_sales_return_items_sale_item` (`sale_item_id`),
 CONSTRAINT `fk_sales_return_items_return` FOREIGN KEY (`return_id`) REFERENCES `sales_returns` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `cash_flow_entries` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `entry_type` varchar(10) NOT NULL,
 `entry_date` date NOT NULL,
 `title` varchar(180) NOT NULL,
 `amount` decimal(12,2) NOT NULL,
 `note` varchar(500) DEFAULT NULL,
 `created_by_admin_id` bigint(20) unsigned DEFAULT NULL,
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 PRIMARY KEY (`id`),
 KEY `idx_cash_flow_entries_date` (`entry_date`,`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `site_settings` (
 `id` int(11) NOT NULL AUTO_INCREMENT,
 `setting_key` varchar(100) NOT NULL,
 `setting_value` text DEFAULT NULL,
 `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
 PRIMARY KEY (`id`),
 UNIQUE KEY `setting_key` (`setting_key`)
) ENGINE=InnoDB AUTO_INCREMENT=19 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `suppliers` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `name` varchar(180) NOT NULL,
 `phone` varchar(40) NOT NULL DEFAULT '',
 `email` varchar(191) DEFAULT NULL,
 `address` text DEFAULT NULL,
 `status` varchar(20) NOT NULL DEFAULT 'active',
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
 PRIMARY KEY (`id`),
 KEY `idx_suppliers_status_name` (`status`,`name`)
) ENGINE=InnoDB AUTO_INCREMENT=3 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `users` (
 `id` int(11) NOT NULL AUTO_INCREMENT,
 `customar_name` varchar(255) NOT NULL,
 `phone` text NOT NULL,
 `address` text DEFAULT NULL,
 `email` varchar(191) DEFAULT NULL,
 `password` varchar(191) NOT NULL,
 `verify_token` text NOT NULL,
 `otp_code` varchar(10) DEFAULT NULL,
 `otp_expires_at` datetime DEFAULT NULL,
 `verify_status` tinyint(4) NOT NULL,
 `phone_verified` tinyint(1) NOT NULL DEFAULT 0,
 `phone_otp` varchar(10) DEFAULT NULL,
 `email_verified` tinyint(1) NOT NULL DEFAULT 0,
 `remember_token` varchar(255) DEFAULT NULL,
 `created_at` datetime NOT NULL,
 `updated_at` timestamp NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
 `reset_token` varchar(255) DEFAULT NULL,
 `reset_at` datetime DEFAULT NULL,
 `reset_count` int(11) NOT NULL,
 `pwd_up_at` datetime DEFAULT NULL,
 `pwd_up_count` int(11) NOT NULL,
 `role` varchar(50) NOT NULL DEFAULT 'user',
 `user_ip` varchar(45) DEFAULT NULL,
 `client_ip` varchar(45) DEFAULT NULL,
 `remote_host` varchar(255) DEFAULT NULL,
 `user_agent` text DEFAULT NULL,
 PRIMARY KEY (`id`)
) ENGINE=InnoDB AUTO_INCREMENT=88 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `user_addresses` (
 `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
 `user_id` bigint(20) unsigned NOT NULL,
 `label` varchar(80) NOT NULL DEFAULT 'Home Address',
 `address` text NOT NULL,
 `is_default` tinyint(1) NOT NULL DEFAULT 0,
 `created_at` datetime NOT NULL DEFAULT current_timestamp(),
 `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
 PRIMARY KEY (`id`),
 KEY `idx_user_addresses_user` (`user_id`,`is_default`,`id`)
) ENGINE=InnoDB AUTO_INCREMENT=4 DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

CREATE TABLE `user_profile_pictures` (
 `user_id` bigint(20) unsigned NOT NULL,
 `image_path` varchar(255) NOT NULL,
 `updated_at` datetime NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
 PRIMARY KEY (`user_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;