-- =============================================================================
-- ATH Móvil Partner Split — sandbox database (MySQL 5.7+ / MariaDB 10.3+)
--
-- Creates the tables the sandbox uses and one set of demo data:
--   * a demo merchant  (an ATH Business account: "Taller Demo PR")
--   * a demo partner   (an integration partner: "My Shop by Complete Shop Manager")
--   * the merchant's consent linking it to that partner (fees capped at 1.00%)
--
-- Run it once in an empty database. Running it again resets the sandbox
-- (every table is dropped and recreated).
-- Nothing here is real money and no real ATH Móvil account is involved.
-- =============================================================================

SET NAMES utf8mb4;

DROP TABLE IF EXISTS sbx_refunds;
DROP TABLE IF EXISTS sbx_tickets;
DROP TABLE IF EXISTS sbx_partner_links;
DROP TABLE IF EXISTS sbx_partners;
DROP TABLE IF EXISTS sbx_merchants;

-- An ATH Business account (the shop). Same two keys ATH Móvil gives every business today.
CREATE TABLE sbx_merchants (
    id             INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    business_name  VARCHAR(120) NOT NULL,
    public_token   VARCHAR(100) NOT NULL,
    private_token  VARCHAR(100) NOT NULL,
    created_at     TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_sbx_merchant_public (public_token)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- An integration partner (a platform such as shop-management software), registered once with ATH Móvil.
-- partner_key_hash = SHA-256 of the partner key sent in the X-Partner-Key header.
-- payout_public_token = the partner's own ATH Business account that receives the fees.
CREATE TABLE sbx_partners (
    id                  INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    partner_id          VARCHAR(40)  NOT NULL,
    partner_name        VARCHAR(120) NOT NULL,
    partner_key_hash    CHAR(64)     NOT NULL,
    payout_public_token VARCHAR(100) NOT NULL,
    created_at          TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_sbx_partner_id (partner_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A merchant's consent: this partner may add a fee to this merchant's payments, up to max_fee_percent.
CREATE TABLE sbx_partner_links (
    id               INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    merchant_id      INT UNSIGNED  NOT NULL,
    partner_id       INT UNSIGNED  NOT NULL,
    max_fee_percent  DECIMAL(5,2)  NOT NULL,
    linked_at        TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    unlinked_at      DATETIME      NULL DEFAULT NULL,
    UNIQUE KEY uq_sbx_link (merchant_id, partner_id),
    CONSTRAINT fk_sbx_link_merchant FOREIGN KEY (merchant_id) REFERENCES sbx_merchants(id) ON DELETE CASCADE,
    CONSTRAINT fk_sbx_link_partner  FOREIGN KEY (partner_id)  REFERENCES sbx_partners(id)  ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A payment ticket (ATH Móvil's "ecommerce" transaction): OPEN → CONFIRM → COMPLETED, or CANCEL.
-- partner_fee / merchant_net are the proposed split, fixed when the ticket is created and paid out at authorization.
CREATE TABLE sbx_tickets (
    id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    ecommerce_id         VARCHAR(40)   NOT NULL,
    merchant_id          INT UNSIGNED  NOT NULL,
    partner_id           INT UNSIGNED  NULL,
    total                DECIMAL(10,2) NOT NULL,
    subtotal             DECIMAL(10,2) NULL,
    tax                  DECIMAL(10,2) NULL,
    partner_fee          DECIMAL(10,2) NOT NULL DEFAULT 0,
    merchant_net         DECIMAL(10,2) NOT NULL,
    phone_number         VARCHAR(15)   NOT NULL,
    metadata1            VARCHAR(40)   NULL,
    metadata2            VARCHAR(40)   NULL,
    items_json           TEXT          NULL,
    status               ENUM('OPEN','CONFIRM','COMPLETED','CANCEL') NOT NULL DEFAULT 'OPEN',
    auth_token_hash      CHAR(64)      NOT NULL,
    reference_number     VARCHAR(40)   NULL,
    total_refunded       DECIMAL(10,2) NOT NULL DEFAULT 0,
    partner_fee_refunded DECIMAL(10,2) NOT NULL DEFAULT 0,
    expires_at           DATETIME      NOT NULL,
    completed_at         DATETIME      NULL,
    created_at           TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_sbx_ticket (ecommerce_id),
    UNIQUE KEY uq_sbx_reference (reference_number),
    KEY idx_sbx_ticket_partner (partner_id, completed_at),
    CONSTRAINT fk_sbx_ticket_merchant FOREIGN KEY (merchant_id) REFERENCES sbx_merchants(id) ON DELETE CASCADE,
    CONSTRAINT fk_sbx_ticket_partner  FOREIGN KEY (partner_id)  REFERENCES sbx_partners(id)  ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A refund of a completed ticket, with how much of it came back from the partner's fee.
CREATE TABLE sbx_refunds (
    id                   INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    refund_reference     VARCHAR(40)   NOT NULL,
    ticket_id            INT UNSIGNED  NOT NULL,
    amount               DECIMAL(10,2) NOT NULL,
    partner_fee_refunded DECIMAL(10,2) NOT NULL DEFAULT 0,
    merchant_refunded    DECIMAL(10,2) NOT NULL,
    message              VARCHAR(50)   NULL,
    created_at           TIMESTAMP     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_sbx_refund (refund_reference),
    CONSTRAINT fk_sbx_refund_ticket FOREIGN KEY (ticket_id) REFERENCES sbx_tickets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- ── Demo data ────────────────────────────────────────────────────────────────
INSERT INTO sbx_merchants (business_name, public_token, private_token) VALUES
    ('Taller Demo PR', 'sandbox-merchant-public-0001', 'sandbox-merchant-private-0001');

INSERT INTO sbx_partners (partner_id, partner_name, partner_key_hash, payout_public_token) VALUES
    ('MYSHOP-0001', 'My Shop by Complete Shop Manager', SHA2('sandbox-partner-key-0001', 256), 'sandbox-partner-payout-0001');

INSERT INTO sbx_partner_links (merchant_id, partner_id, max_fee_percent)
    SELECT m.id, p.id, 1.00 FROM sbx_merchants m, sbx_partners p
     WHERE m.public_token = 'sandbox-merchant-public-0001' AND p.partner_id = 'MYSHOP-0001';
