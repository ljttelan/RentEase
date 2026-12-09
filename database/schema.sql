-- phpMyAdmin SQL Dump
-- version 5.2.1
-- https://www.phpmyadmin.net/
--
-- Host: 127.0.0.1
-- Generation Time: Nov 30, 2026 at 12:20 PM
-- Server version: 10.4.32-MariaDB
-- PHP Version: 8.2.12

SET SQL_MODE = "NO_AUTO_VALUE_ON_ZERO";
START TRANSACTION;
SET time_zone = "+00:00";


/*!40101 SET @OLD_CHARACTER_SET_CLIENT=@@CHARACTER_SET_CLIENT */;
/*!40101 SET @OLD_CHARACTER_SET_RESULTS=@@CHARACTER_SET_RESULTS */;
/*!40101 SET @OLD_COLLATION_CONNECTION=@@COLLATION_CONNECTION */;
/*!40101 SET NAMES utf8mb4 */;

--
-- Database: `hearthsocial_db`
--

-- --------------------------------------------------------

--
-- Table structure for table `audit_logs`
--

CREATE TABLE `audit_logs` (
  `id` int(11) NOT NULL,
  `user_id` int(11) DEFAULT NULL,
  `email` varchar(255) NOT NULL,
  `action` varchar(100) NOT NULL,
  `ip_address` varchar(45) NOT NULL,
  `status` enum('SUCCESS','FAILED') NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `audit_logs`
--

INSERT INTO `audit_logs` (`id`, `user_id`, `email`, `action`, `ip_address`, `status`, `created_at`) VALUES
(44, 28, 'renter1@rentease.example.com', 'LOGIN', '::1', 'SUCCESS', '2026-11-28 07:16:28'),
(45, 26, 'owner1@rentease.example.com', 'LOGIN', '::1', 'SUCCESS', '2026-11-28 07:23:48'),
(46, 28, 'renter1@rentease.example.com', 'LOGIN', '::1', 'SUCCESS', '2026-11-28 07:25:23'),
(47, 28, 'renter1@rentease.example.com', 'LOGIN', '::1', 'SUCCESS', '2026-11-28 09:43:23'),
(48, NULL, 'renter.demo@hearthsocial.test', 'FAILED_LOGIN', '::1', 'FAILED', '2026-11-28 10:02:48'),
(49, NULL, 'renter.demo@hearthsocial.test', 'FAILED_LOGIN', '::1', 'FAILED', '2026-11-28 10:03:00'),
(50, 26, 'owner1@rentease.example.com', 'LOGIN', '::1', 'SUCCESS', '2026-11-28 10:03:29'),
(51, NULL, 'renter.demo@hearthsocial.test', 'FAILED_LOGIN', '::1', 'FAILED', '2026-11-29 02:37:02'),
(52, NULL, 'renter.demo@hearthsocial.test', 'FAILED_LOGIN', '::1', 'FAILED', '2026-11-29 02:37:19'),
(53, 28, 'renter1@rentease.example.com', 'LOGIN', '::1', 'SUCCESS', '2026-11-29 02:45:56'),
(57, 28, 'renter1@rentease.example.com', 'LOGIN', '::1', 'SUCCESS', '2026-11-29 04:20:59'),
(58, 26, 'owner1@rentease.example.com', 'LOGIN', '::1', 'SUCCESS', '2026-11-29 08:13:31'),
(59, 26, 'owner1@rentease.example.com', 'LOGIN', '::1', 'SUCCESS', '2026-11-29 08:14:26'),
(60, 27, 'owner2@rentease.example.com', 'LOGIN', '::1', 'SUCCESS', '2026-11-29 08:15:26'),
(61, 26, 'owner1@rentease.example.com', 'LOGIN', '::1', 'SUCCESS', '2026-11-29 09:04:52'),
(62, 28, 'renter1@rentease.example.com', 'LOGIN', '::1', 'SUCCESS', '2026-11-30 03:33:26'),
(63, 26, 'owner1@rentease.example.com', 'LOGIN', '::1', 'SUCCESS', '2026-11-30 05:59:19');

-- --------------------------------------------------------

--
-- Table structure for table `listings`
--

CREATE TABLE `listings` (
  `id` int(10) UNSIGNED NOT NULL,
  `title` varchar(120) NOT NULL,
  `description` text NOT NULL,
  `address` varchar(255) NOT NULL,
  `city` varchar(120) NOT NULL,
  `property_type` enum('House','Apartment','Condo','Townhouse') NOT NULL DEFAULT 'House',
  `price` decimal(12,2) NOT NULL,
  `bedrooms` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `bathrooms` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `floors` tinyint(3) UNSIGNED NOT NULL DEFAULT 1,
  `image_url` varchar(2048) DEFAULT NULL,
  `submitted_by` int(11) DEFAULT NULL,
  `status` enum('Available','Reserved','Pending','Rejected','Rented') NOT NULL DEFAULT 'Available',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `listings`
--

INSERT INTO `listings` (`id`, `title`, `description`, `address`, `city`, `property_type`, `price`, `bedrooms`, `bathrooms`, `image_url`, `submitted_by`, `status`, `created_at`, `updated_at`) VALUES
(20, 'Mahogany Street Studio', 'A bright, furnished studio with warm wood details and an easy commute to shops and transit.', 'Mahogany Street, San Isidro', 'Makati City', 'Apartment', 18000.00, 1, 1, 'assets/rentals/arch-1.jpg', 26, 'Available', '2026-11-28 06:51:14', '2026-11-28 06:51:14'),
(21, 'Sunlit Garden Apartment', 'A calm two-bedroom home with leafy views, a generous living area, and room to work from home.', 'Palm Avenue, Kapitolyo', 'Pasig City', 'Apartment', 26500.00, 2, 1, 'assets/rentals/arch-2.jpg', 26, 'Available', '2026-11-28 06:51:14', '2026-12-02 11:11:00'),
(22, 'Casa Verde Townhouse', 'A welcoming townhouse with an open-plan kitchen, comfortable bedrooms, and a private outdoor space.', 'Lahug', 'Cebu City', 'Townhouse', 32000.00, 3, 2, 'assets/rentals/arch-3.jpg', 27, 'Available', '2026-11-28 06:51:14', '2026-11-28 06:51:14'),
(23, 'Quiet Hillside Home', 'A relaxed, light-filled home with a garden feel and space for family or friends to settle in.', 'Outlook Drive', 'Baguio City', 'House', 28000.00, 2, 1, 'assets/rentals/arch-4.jpg', 27, 'Available', '2026-11-28 06:51:14', '2026-11-28 06:52:37');

-- --------------------------------------------------------

--
-- Table structure for table `listing_edit_requests`
--

CREATE TABLE `listing_edit_requests` (
  `id` int(10) UNSIGNED NOT NULL,
  `listing_id` int(10) UNSIGNED NOT NULL,
  `user_id` int(11) NOT NULL,
  `message` text NOT NULL,
  `status` enum('Pending','Reviewed') NOT NULL DEFAULT 'Pending',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `listing_edit_submissions`
--

CREATE TABLE `listing_edit_submissions` (
  `id` int(10) UNSIGNED NOT NULL,
  `listing_id` int(10) UNSIGNED NOT NULL,
  `user_id` int(11) NOT NULL,
  `title` varchar(120) NOT NULL,
  `description` text NOT NULL,
  `address` varchar(255) NOT NULL,
  `city` varchar(120) NOT NULL,
  `property_type` enum('House','Apartment','Condo','Townhouse') NOT NULL,
  `price` decimal(12,2) NOT NULL,
  `bedrooms` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `bathrooms` tinyint(3) UNSIGNED NOT NULL DEFAULT 0,
  `floors` tinyint(3) UNSIGNED NOT NULL DEFAULT 1,
  `image_url` varchar(2048) DEFAULT NULL,
  `status` enum('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `listing_messages`
--

CREATE TABLE `listing_messages` (
  `id` bigint(20) UNSIGNED NOT NULL,
  `listing_id` int(10) UNSIGNED NOT NULL,
  `sender_id` int(11) NOT NULL,
  `recipient_id` int(11) NOT NULL,
  `message` text NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `read_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `owner_applications`
--

CREATE TABLE `owner_applications` (
  `user_id` int(11) NOT NULL,
  `government_id_file` varchar(64) DEFAULT NULL,
  `ownership_proof_file` varchar(64) DEFAULT NULL,
  `status` enum('Pending','Approved','Rejected') NOT NULL DEFAULT 'Pending',
  `admin_note` varchar(1000) DEFAULT NULL,
  `submitted_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `rental_payments`
--

CREATE TABLE `rental_payments` (
  `id` int(10) UNSIGNED NOT NULL,
  `rental_request_id` int(10) UNSIGNED NOT NULL,
  `due_date` date NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `paid_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `recorded_by` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `rental_payment_reports`
--

CREATE TABLE `rental_payment_reports` (
  `id` int(10) UNSIGNED NOT NULL,
  `rental_request_id` int(10) UNSIGNED NOT NULL,
  `payment_type` enum('BookingFee','MonthlyRent') NOT NULL,
  `due_date` date DEFAULT NULL,
  `amount` decimal(12,2) NOT NULL,
  `payment_method` varchar(40) NOT NULL,
  `reference` varchar(120) NOT NULL,
  `status` enum('Pending','Verified','Rejected','Refunded') NOT NULL DEFAULT 'Pending',
  `gateway_status` varchar(40) NOT NULL DEFAULT 'NotStarted',
  `provider_checkout_id` varchar(120) DEFAULT NULL,
  `checkout_url` varchar(2048) DEFAULT NULL,
  `payout_status` enum('NotReady','Pending','PaidOut','NotRequired') NOT NULL DEFAULT 'NotReady',
  `payout_reference` varchar(120) DEFAULT NULL,
  `payout_recorded_at` timestamp NULL DEFAULT NULL,
  `payout_recorded_by` int(11) DEFAULT NULL,
  `refund_reference` varchar(120) DEFAULT NULL,
  `refund_note` varchar(500) DEFAULT NULL,
  `refunded_at` timestamp NULL DEFAULT NULL,
  `refunded_by` int(11) DEFAULT NULL,
  `refund_request_status` enum('None','Pending','Approved','Rejected') NOT NULL DEFAULT 'None',
  `refund_request_note` varchar(500) DEFAULT NULL,
  `refund_requested_at` timestamp NULL DEFAULT NULL,
  `refund_request_reviewed_at` timestamp NULL DEFAULT NULL,
  `refund_request_reviewed_by` int(11) DEFAULT NULL,
  `refund_request_admin_note` varchar(500) DEFAULT NULL,
  `refund_admin_override` tinyint(1) NOT NULL DEFAULT 0,
  `review_note` varchar(500) DEFAULT NULL,
  `submitted_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `rental_booking_fee_submissions`
--

CREATE TABLE `rental_booking_fee_submissions` (
  `id` int(10) UNSIGNED NOT NULL,
  `rental_request_id` int(10) UNSIGNED NOT NULL,
  `amount` decimal(12,2) NOT NULL,
  `payment_method` varchar(40) NOT NULL,
  `status` enum('PendingAdminReview','PendingOwnerReview','ApprovedWaitingForRent','RentBalanceRequested','RejectedByAdmin') NOT NULL DEFAULT 'PendingAdminReview',
  `submitted_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `rental_payment_reminders`
--

CREATE TABLE `rental_payment_reminders` (
  `id` int(10) UNSIGNED NOT NULL,
  `rental_request_id` int(10) UNSIGNED NOT NULL,
  `due_date` date NOT NULL,
  `sent_by` int(11) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `rental_eviction_notices`
--

CREATE TABLE `rental_eviction_notices` (
  `id` int(10) UNSIGNED NOT NULL,
  `rental_request_id` int(10) UNSIGNED NOT NULL,
  `owner_id` int(11) DEFAULT NULL,
  `effective_date` date NOT NULL,
  `reason` varchar(1000) NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `user_reports`
--

CREATE TABLE `user_reports` (
  `id` int(10) UNSIGNED NOT NULL,
  `reporter_id` int(11) DEFAULT NULL,
  `reported_user_id` int(11) NOT NULL,
  `listing_id` int(10) UNSIGNED DEFAULT NULL,
  `reason` varchar(80) NOT NULL,
  `details` text NOT NULL,
  `status` enum('Pending','Upheld','Dismissed') NOT NULL DEFAULT 'Pending',
  `review_note` varchar(500) DEFAULT NULL,
  `reviewed_by` int(11) DEFAULT NULL,
  `reviewed_at` timestamp NULL DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- --------------------------------------------------------

--
-- Table structure for table `rental_requests`
--

CREATE TABLE `rental_requests` (
  `id` int(10) UNSIGNED NOT NULL,
  `listing_id` int(10) UNSIGNED NOT NULL,
  `user_id` int(11) NOT NULL,
  `message` text DEFAULT NULL,
  `status` enum('Pending','Awaiting Booking Fee','Booking Fee Under Review','Approved','Completed','Rejected','Cancelled') NOT NULL DEFAULT 'Pending',
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  `updated_at` timestamp NOT NULL DEFAULT current_timestamp() ON UPDATE current_timestamp(),
  `check_in_date` date DEFAULT NULL,
  `check_out_date` date DEFAULT NULL,
  `completed_at` timestamp NULL DEFAULT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Table structure for table `rental_ratings`
--

CREATE TABLE `rental_ratings` (
  `id` int(10) unsigned NOT NULL,
  `rental_request_id` int(10) unsigned NOT NULL,
  `listing_id` int(10) unsigned NOT NULL,
  `reviewer_id` int(11) NOT NULL,
  `reviewee_id` int(11) DEFAULT NULL,
  `review_type` enum('Home','Renter') NOT NULL,
  `rating` tinyint(3) unsigned NOT NULL,
  `comment` varchar(1000) DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  CONSTRAINT `rental_rating_value_check` CHECK (`rating` between 1 and 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `rental_requests`
--

INSERT INTO `rental_requests` (`id`, `listing_id`, `user_id`, `message`, `status`, `created_at`, `updated_at`, `check_in_date`, `check_out_date`) VALUES
(7, 23, 28, 'i\'d have to stay for a 2 month stay', 'Pending', '2026-11-29 04:47:46', '2026-11-29 04:47:46', '2026-11-29', '2027-01-29'),
(8, 21, 28, NULL, 'Rejected', '2026-11-29 08:13:09', '2026-12-02 11:11:00', '2026-11-29', '2026-12-29');

-- --------------------------------------------------------

--
-- Table structure for table `users`
--

CREATE TABLE `users` (
  `id` int(11) NOT NULL,
  `email` varchar(255) NOT NULL,
  `password_hash` varchar(255) NOT NULL,
  `full_name` varchar(100) NOT NULL,
  `role` varchar(50) NOT NULL DEFAULT 'Renter',
  `status` enum('active','suspended') DEFAULT 'active',
  `last_login` datetime DEFAULT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Table structure for table `rental_rating_notification_views`
--

CREATE TABLE `rental_rating_notification_views` (
  `rental_request_id` int(10) unsigned NOT NULL,
  `user_id` int(11) NOT NULL,
  `seen_at` timestamp NOT NULL DEFAULT current_timestamp()
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE `listing_bookmarks` (
  `user_id` int(11) NOT NULL,
  `listing_id` int(10) unsigned NOT NULL,
  `created_at` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`user_id`,`listing_id`),
  KEY `listing_bookmarks_listing` (`listing_id`),
  CONSTRAINT `listing_bookmarks_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  CONSTRAINT `listing_bookmarks_listing_fk` FOREIGN KEY (`listing_id`) REFERENCES `listings` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

--
-- Dumping data for table `users`
--

INSERT INTO `users` (`id`, `email`, `password_hash`, `full_name`, `role`, `status`, `last_login`, `created_at`) VALUES
(25, 'admin@rentease.example.com', '$2y$10$1e0.DpkTRDA0ONFbZI/uYOSLxO1z.Olq22XAVGZTY7hiIWB4k16cK', 'RentEase Demo Admin', 'Admin', 'active', '2026-11-29 11:28:45', '2026-11-28 06:51:14'),
(26, 'owner1@rentease.example.com', '$2y$10$1e0.DpkTRDA0ONFbZI/uYOSLxO1z.Olq22XAVGZTY7hiIWB4k16cK', 'Mia Santos', 'Property owner', 'active', '2026-11-30 13:59:19', '2026-11-28 06:51:14'),
(27, 'owner2@rentease.example.com', '$2y$10$1e0.DpkTRDA0ONFbZI/uYOSLxO1z.Olq22XAVGZTY7hiIWB4k16cK', 'Gabriel Reyes', 'Property owner', 'active', '2026-11-29 16:15:26', '2026-11-28 06:51:14'),
(28, 'renter1@rentease.example.com', '$2y$10$1e0.DpkTRDA0ONFbZI/uYOSLxO1z.Olq22XAVGZTY7hiIWB4k16cK', 'Ava Cruz', 'Renter', 'active', '2026-11-30 11:33:26', '2026-11-28 06:51:14'),
(29, 'renter2@rentease.example.com', '$2y$10$1e0.DpkTRDA0ONFbZI/uYOSLxO1z.Olq22XAVGZTY7hiIWB4k16cK', 'Noah Lim', 'Renter', 'active', NULL, '2026-11-28 06:51:14'),
(30, 'renter3@rentease.example.com', '$2y$10$1e0.DpkTRDA0ONFbZI/uYOSLxO1z.Olq22XAVGZTY7hiIWB4k16cK', 'Luca Flores', 'Renter', 'active', NULL, '2026-12-04 00:00:00'),
(31, 'renter4@rentease.example.com', '$2y$10$1e0.DpkTRDA0ONFbZI/uYOSLxO1z.Olq22XAVGZTY7hiIWB4k16cK', 'Priya Dela Cruz', 'Renter', 'active', NULL, '2026-12-04 00:00:00'),
(32, 'renter5@rentease.example.com', '$2y$10$1e0.DpkTRDA0ONFbZI/uYOSLxO1z.Olq22XAVGZTY7hiIWB4k16cK', 'Diego Ramos', 'Renter', 'active', NULL, '2026-12-04 00:00:00'),
(33, 'renter6@rentease.example.com', '$2y$10$1e0.DpkTRDA0ONFbZI/uYOSLxO1z.Olq22XAVGZTY7hiIWB4k16cK', 'Chloe Garcia', 'Renter', 'active', NULL, '2026-12-04 00:00:00');

--
-- Demo rental history and mutual reviews for the sample listings.
-- All demo accounts use the password RentEaseDemo!2026.
--

INSERT INTO `rental_requests`
  (`id`, `listing_id`, `user_id`, `message`, `status`, `created_at`, `updated_at`, `check_in_date`, `check_out_date`, `completed_at`) VALUES
(9, 20, 30, 'RentEase demo review seed', 'Completed', '2026-05-01 12:00:00', '2026-06-02 12:00:00', '2026-04-01', '2026-06-01', '2026-06-02 12:00:00'),
(10, 20, 31, 'RentEase demo review seed', 'Completed', '2026-05-01 12:00:00', '2026-06-02 12:00:00', '2026-04-01', '2026-06-01', '2026-06-02 12:00:00'),
(11, 21, 30, 'RentEase demo review seed', 'Completed', '2026-05-01 12:00:00', '2026-06-02 12:00:00', '2026-04-01', '2026-06-01', '2026-06-02 12:00:00'),
(12, 21, 32, 'RentEase demo review seed', 'Completed', '2026-05-01 12:00:00', '2026-06-02 12:00:00', '2026-04-01', '2026-06-01', '2026-06-02 12:00:00'),
(13, 22, 31, 'RentEase demo review seed', 'Completed', '2026-05-01 12:00:00', '2026-06-02 12:00:00', '2026-04-01', '2026-06-01', '2026-06-02 12:00:00'),
(14, 22, 33, 'RentEase demo review seed', 'Completed', '2026-05-01 12:00:00', '2026-06-02 12:00:00', '2026-04-01', '2026-06-01', '2026-06-02 12:00:00'),
(15, 23, 32, 'RentEase demo review seed', 'Completed', '2026-05-01 12:00:00', '2026-06-02 12:00:00', '2026-04-01', '2026-06-01', '2026-06-02 12:00:00'),
(16, 23, 33, 'RentEase demo review seed', 'Completed', '2026-05-01 12:00:00', '2026-06-02 12:00:00', '2026-04-01', '2026-06-01', '2026-06-02 12:00:00');

INSERT INTO `rental_ratings`
  (`id`, `rental_request_id`, `listing_id`, `reviewer_id`, `reviewee_id`, `review_type`, `rating`, `comment`, `created_at`) VALUES
(1, 9, 20, 30, 26, 'Home', 5, 'Bright, comfortable studio and an easy commute. Check-in was smooth.', '2026-06-02 12:00:00'),
(2, 10, 20, 31, 26, 'Home', 4, 'A well-kept furnished space close to transit and shops.', '2026-06-02 12:00:00'),
(3, 11, 21, 30, 26, 'Home', 5, 'Leafy views and a quiet workspace made this a lovely stay.', '2026-06-02 12:00:00'),
(4, 12, 21, 32, 26, 'Home', 5, 'Spacious living area and a peaceful neighborhood.', '2026-06-02 12:00:00'),
(5, 13, 22, 31, 27, 'Home', 5, 'Loved the open kitchen and private outdoor space.', '2026-06-02 12:00:00'),
(6, 14, 22, 33, 27, 'Home', 4, 'Comfortable townhouse with plenty of room for our stay.', '2026-06-02 12:00:00'),
(7, 15, 23, 32, 27, 'Home', 4, 'Bright rooms and a restful garden setting.', '2026-06-02 12:00:00'),
(8, 16, 23, 33, 27, 'Home', 5, 'A peaceful home with generous space and thoughtful details.', '2026-06-02 12:00:00'),
(9, 9, 20, 26, 30, 'Renter', 5, 'Clear communication and a considerate guest who left the home tidy.', '2026-06-02 12:00:00'),
(10, 10, 20, 26, 31, 'Renter', 5, 'A respectful renter and easy to coordinate with.', '2026-06-02 12:00:00'),
(11, 11, 21, 26, 30, 'Renter', 5, 'Reliable, thoughtful, and welcome back any time.', '2026-06-02 12:00:00'),
(12, 12, 21, 26, 32, 'Renter', 5, 'Friendly communication and took great care of the apartment.', '2026-06-02 12:00:00'),
(13, 13, 22, 27, 31, 'Renter', 5, 'A responsible guest who followed the house guidelines.', '2026-06-02 12:00:00'),
(14, 14, 22, 27, 33, 'Renter', 5, 'Easy to communicate with and left the home in good condition.', '2026-06-02 12:00:00'),
(15, 15, 23, 27, 32, 'Renter', 5, 'A considerate renter who kept everything in excellent shape.', '2026-06-02 12:00:00'),
(16, 16, 23, 27, 33, 'Renter', 5, 'Great communication throughout the stay.', '2026-06-02 12:00:00');

--
-- Indexes for dumped tables
--

--
-- Indexes for table `audit_logs`
--
ALTER TABLE `audit_logs`
  ADD PRIMARY KEY (`id`),
  ADD KEY `user_id` (`user_id`);

--
-- Indexes for table `listings`
--
ALTER TABLE `listings`
  ADD PRIMARY KEY (`id`),
  ADD KEY `listings_status_created` (`status`,`created_at`),
  ADD KEY `listings_city` (`city`),
  ADD KEY `listings_submitted_by` (`submitted_by`);

--
-- Indexes for table `listing_edit_requests`
--
ALTER TABLE `listing_edit_requests`
  ADD PRIMARY KEY (`id`),
  ADD KEY `listing_edit_requests_status_created` (`status`,`created_at`),
  ADD KEY `listing_edit_requests_listing_user` (`listing_id`,`user_id`,`id`),
  ADD KEY `listing_edit_request_user_fk` (`user_id`);

--
-- Indexes for table `listing_edit_submissions`
--
ALTER TABLE `listing_edit_submissions`
  ADD PRIMARY KEY (`id`),
  ADD KEY `listing_edit_submissions_status_created` (`status`,`created_at`),
  ADD KEY `listing_edit_submissions_listing_user` (`listing_id`,`user_id`,`id`),
  ADD KEY `listing_edit_submission_user_fk` (`user_id`);

--
-- Indexes for table `listing_messages`
--
ALTER TABLE `listing_messages`
  ADD PRIMARY KEY (`id`),
  ADD KEY `listing_messages_thread` (`listing_id`,`sender_id`,`recipient_id`,`created_at`),
  ADD KEY `listing_messages_inbox` (`recipient_id`,`read_at`,`created_at`),
  ADD KEY `listing_message_sender_fk` (`sender_id`);

--
-- Indexes for table `owner_applications`
--
ALTER TABLE `owner_applications`
  ADD PRIMARY KEY (`user_id`),
  ADD KEY `owner_applications_status_submitted` (`status`,`submitted_at`),
  ADD KEY `owner_applications_reviewer_fk` (`reviewed_by`);

--
-- Indexes for table `rental_payments`
--
ALTER TABLE `rental_payments`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `rental_payments_request_due` (`rental_request_id`,`due_date`),
  ADD KEY `rental_payments_due_date` (`due_date`),
  ADD KEY `rental_payment_recorder_fk` (`recorded_by`);

--
-- Indexes for table `rental_payment_reports`
--
ALTER TABLE `rental_payment_reports`
  ADD PRIMARY KEY (`id`),
  ADD KEY `rental_payment_reports_request_due` (`rental_request_id`,`due_date`,`status`),
  ADD KEY `rental_payment_reports_status_submitted` (`status`,`submitted_at`),
  ADD KEY `rental_payment_report_reviewer_fk` (`reviewed_by`),
  ADD KEY `rental_payment_reports_payout` (`payout_status`,`status`),
  ADD UNIQUE KEY `rental_payment_reports_checkout` (`provider_checkout_id`),
  ADD KEY `rental_payment_report_payout_recorder_fk` (`payout_recorded_by`),
  ADD KEY `rental_payment_report_refund_recorder_fk` (`refunded_by`),
  ADD KEY `rental_payment_report_refund_request_status` (`refund_request_status`,`refund_requested_at`),
  ADD KEY `rental_payment_report_refund_request_reviewer_fk` (`refund_request_reviewed_by`);

--
-- Indexes for table `rental_booking_fee_submissions`
--
ALTER TABLE `rental_booking_fee_submissions`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `rental_booking_fee_submission_request` (`rental_request_id`),
  ADD KEY `rental_booking_fee_submission_status` (`status`,`submitted_at`),
  ADD KEY `rental_booking_fee_submission_reviewer_fk` (`reviewed_by`);

--
-- Indexes for table `rental_payment_reminders`
--
ALTER TABLE `rental_payment_reminders`
  ADD PRIMARY KEY (`id`),
  ADD KEY `rental_payment_reminder_period` (`rental_request_id`,`due_date`,`created_at`),
  ADD KEY `rental_payment_reminder_sender` (`sent_by`);

--
-- Indexes for table `rental_eviction_notices`
--
ALTER TABLE `rental_eviction_notices`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `rental_eviction_notice_request` (`rental_request_id`),
  ADD KEY `rental_eviction_notice_owner` (`owner_id`);

--
-- Indexes for table `user_reports`
--
ALTER TABLE `user_reports`
  ADD PRIMARY KEY (`id`),
  ADD KEY `user_reports_status_created` (`status`,`created_at`),
  ADD KEY `user_reports_reported_status` (`reported_user_id`,`status`,`created_at`),
  ADD KEY `user_reports_reporter_target_listing` (`reporter_id`,`reported_user_id`,`listing_id`);

--
-- Indexes for table `rental_requests`
--
ALTER TABLE `rental_requests`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `rental_request_listing_user` (`listing_id`,`user_id`),
  ADD KEY `rental_requests_status_created` (`status`,`created_at`),
  ADD KEY `rental_request_user_fk` (`user_id`);

--
-- Indexes for table `rental_ratings`
--
ALTER TABLE `rental_ratings`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `rental_ratings_request_reviewer` (`rental_request_id`,`reviewer_id`),
  ADD KEY `rental_ratings_listing_type` (`listing_id`,`review_type`,`created_at`),
  ADD KEY `rental_ratings_reviewee_type` (`reviewee_id`,`review_type`,`created_at`);

--
-- Indexes for table `rental_rating_notification_views`
--
ALTER TABLE `rental_rating_notification_views`
  ADD PRIMARY KEY (`rental_request_id`,`user_id`),
  ADD KEY `rental_rating_notification_user_fk` (`user_id`);

--
-- Indexes for table `users`
--
ALTER TABLE `users`
  ADD PRIMARY KEY (`id`),
  ADD UNIQUE KEY `email` (`email`);

--
-- AUTO_INCREMENT for dumped tables
--

--
-- AUTO_INCREMENT for table `audit_logs`
--
ALTER TABLE `audit_logs`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=64;

--
-- AUTO_INCREMENT for table `listings`
--
ALTER TABLE `listings`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=24;

--
-- AUTO_INCREMENT for table `listing_edit_requests`
--
ALTER TABLE `listing_edit_requests`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=2;

--
-- AUTO_INCREMENT for table `listing_edit_submissions`
--
ALTER TABLE `listing_edit_submissions`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `listing_messages`
--
ALTER TABLE `listing_messages`
  MODIFY `id` bigint(20) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=5;

--
-- AUTO_INCREMENT for table `rental_payments`
--
ALTER TABLE `rental_payments`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `rental_payment_reports`
--
ALTER TABLE `rental_payment_reports`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `rental_booking_fee_submissions`
--
ALTER TABLE `rental_booking_fee_submissions`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `rental_payment_reminders`
--
ALTER TABLE `rental_payment_reminders`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `rental_eviction_notices`
--
ALTER TABLE `rental_eviction_notices`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `user_reports`
--
ALTER TABLE `user_reports`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `rental_requests`
--
ALTER TABLE `rental_requests`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=9;

--
-- AUTO_INCREMENT for table `rental_ratings`
--
ALTER TABLE `rental_ratings`
  MODIFY `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT;

--
-- AUTO_INCREMENT for table `users`
--
ALTER TABLE `users`
  MODIFY `id` int(11) NOT NULL AUTO_INCREMENT, AUTO_INCREMENT=32;

--
-- Constraints for dumped tables
--

--
-- Constraints for table `audit_logs`
--
ALTER TABLE `audit_logs`
  ADD CONSTRAINT `audit_logs_ibfk_1` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `listings`
--
ALTER TABLE `listings`
  ADD CONSTRAINT `listings_submitter_fk` FOREIGN KEY (`submitted_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `listing_edit_requests`
--
ALTER TABLE `listing_edit_requests`
  ADD CONSTRAINT `listing_edit_request_listing_fk` FOREIGN KEY (`listing_id`) REFERENCES `listings` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `listing_edit_request_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `listing_edit_submissions`
--
ALTER TABLE `listing_edit_submissions`
  ADD CONSTRAINT `listing_edit_submission_listing_fk` FOREIGN KEY (`listing_id`) REFERENCES `listings` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `listing_edit_submission_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `listing_messages`
--
ALTER TABLE `listing_messages`
  ADD CONSTRAINT `listing_message_listing_fk` FOREIGN KEY (`listing_id`) REFERENCES `listings` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `listing_message_recipient_fk` FOREIGN KEY (`recipient_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `listing_message_sender_fk` FOREIGN KEY (`sender_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `owner_applications`
--
ALTER TABLE `owner_applications`
  ADD CONSTRAINT `owner_applications_reviewer_fk` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `owner_applications_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `rental_payments`
--
ALTER TABLE `rental_payments`
  ADD CONSTRAINT `rental_payment_recorder_fk` FOREIGN KEY (`recorded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `rental_payment_request_fk` FOREIGN KEY (`rental_request_id`) REFERENCES `rental_requests` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `rental_payment_reports`
--
ALTER TABLE `rental_payment_reports`
  ADD CONSTRAINT `rental_payment_report_request_fk` FOREIGN KEY (`rental_request_id`) REFERENCES `rental_requests` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `rental_payment_report_reviewer_fk` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `rental_payment_report_payout_recorder_fk` FOREIGN KEY (`payout_recorded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `rental_payment_report_refund_recorder_fk` FOREIGN KEY (`refunded_by`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `rental_payment_report_refund_request_reviewer_fk` FOREIGN KEY (`refund_request_reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `rental_booking_fee_submissions`
--
ALTER TABLE `rental_booking_fee_submissions`
  ADD CONSTRAINT `rental_booking_fee_submission_request_fk` FOREIGN KEY (`rental_request_id`) REFERENCES `rental_requests` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `rental_booking_fee_submission_reviewer_fk` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `rental_payment_reminders`
--
ALTER TABLE `rental_payment_reminders`
  ADD CONSTRAINT `rental_payment_reminder_request_fk` FOREIGN KEY (`rental_request_id`) REFERENCES `rental_requests` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `rental_payment_reminder_sender_fk` FOREIGN KEY (`sent_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `rental_eviction_notices`
--
ALTER TABLE `rental_eviction_notices`
  ADD CONSTRAINT `rental_eviction_notice_request_fk` FOREIGN KEY (`rental_request_id`) REFERENCES `rental_requests` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `rental_eviction_notice_owner_fk` FOREIGN KEY (`owner_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `user_reports`
--
ALTER TABLE `user_reports`
  ADD CONSTRAINT `user_reports_reporter_fk` FOREIGN KEY (`reporter_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `user_reports_reported_user_fk` FOREIGN KEY (`reported_user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `user_reports_listing_fk` FOREIGN KEY (`listing_id`) REFERENCES `listings` (`id`) ON DELETE SET NULL,
  ADD CONSTRAINT `user_reports_reviewer_fk` FOREIGN KEY (`reviewed_by`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `rental_requests`
--
ALTER TABLE `rental_requests`
  ADD CONSTRAINT `rental_request_listing_fk` FOREIGN KEY (`listing_id`) REFERENCES `listings` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `rental_request_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

--
-- Constraints for table `rental_ratings`
--
ALTER TABLE `rental_ratings`
  ADD CONSTRAINT `rental_rating_request_fk` FOREIGN KEY (`rental_request_id`) REFERENCES `rental_requests` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `rental_rating_listing_fk` FOREIGN KEY (`listing_id`) REFERENCES `listings` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `rental_rating_reviewer_fk` FOREIGN KEY (`reviewer_id`) REFERENCES `users` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `rental_rating_reviewee_fk` FOREIGN KEY (`reviewee_id`) REFERENCES `users` (`id`) ON DELETE SET NULL;

--
-- Constraints for table `rental_rating_notification_views`
--
ALTER TABLE `rental_rating_notification_views`
  ADD CONSTRAINT `rental_rating_notification_request_fk` FOREIGN KEY (`rental_request_id`) REFERENCES `rental_requests` (`id`) ON DELETE CASCADE,
  ADD CONSTRAINT `rental_rating_notification_user_fk` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;
COMMIT;

/*!40101 SET CHARACTER_SET_CLIENT=@OLD_CHARACTER_SET_CLIENT */;
/*!40101 SET CHARACTER_SET_RESULTS=@OLD_CHARACTER_SET_RESULTS */;
/*!40101 SET COLLATION_CONNECTION=@OLD_COLLATION_CONNECTION */;
