-- Riko Budget - Datenbankschema (MySQL/MariaDB, utf8mb4)
-- Wird von install.php automatisch eingespielt (mehrfach gefahrlos ausfuehrbar).

CREATE TABLE IF NOT EXISTS users (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    midata_id       INT UNSIGNED NULL UNIQUE,
    username        VARCHAR(100) NULL UNIQUE,
    password_hash   VARCHAR(255) NULL,
    display_name    VARCHAR(200) NOT NULL DEFAULT '',
    email           VARCHAR(255) NULL,
    role            ENUM('user','admin') NOT NULL DEFAULT 'user',
    aktiv           TINYINT(1) NOT NULL DEFAULT 1,
    midata_rollen   TEXT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    last_login      DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Nextcloud-Verbindung pro User (App-Passwort aus Login Flow v2, verschluesselt)
CREATE TABLE IF NOT EXISTS nc_verbindungen (
    user_id         INT UNSIGNED PRIMARY KEY,
    nc_login        VARCHAR(255) NOT NULL,
    nc_user_id      VARCHAR(255) NOT NULL,
    app_passwort    TEXT NOT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_ncv_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS budgets (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(200) NOT NULL,
    beschreibung    TEXT NULL,
    datum_von       DATE NULL,
    datum_bis       DATE NULL,
    status          ENUM('budget','abrechnung','abgeschlossen') NOT NULL DEFAULT 'budget',
    inhalt          LONGTEXT NOT NULL,
    version         INT UNSIGNED NOT NULL DEFAULT 1,
    nc_fileid       VARCHAR(64) NULL,
    nc_pfad         VARCHAR(1000) NULL,
    export_format   ENUM('beide','xlsx','pdf') NOT NULL DEFAULT 'beide',
    export_status   VARCHAR(20) NULL,
    export_meldung  TEXT NULL,
    export_at       DATETIME NULL,
    geloescht       TINYINT(1) NOT NULL DEFAULT 0,
    created_by      INT UNSIGNED NULL,
    updated_by      INT UNSIGNED NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_budgets_status (status, geloescht)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Pro User aufgeloester Pfad zum Budgetordner (Freigaben liegen pro User an anderem Ort)
CREATE TABLE IF NOT EXISTS budget_nc_pfade (
    budget_id       INT UNSIGNED NOT NULL,
    user_id         INT UNSIGNED NOT NULL,
    pfad            VARCHAR(1000) NULL,
    rechte          VARCHAR(40) NULL,
    geprueft_at     DATETIME NOT NULL,
    PRIMARY KEY (budget_id, user_id),
    CONSTRAINT fk_bnp_budget FOREIGN KEY (budget_id) REFERENCES budgets(id) ON DELETE CASCADE,
    CONSTRAINT fk_bnp_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS belege (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    budget_id       INT UNSIGNED NOT NULL,
    nr              INT UNSIGNED NOT NULL,
    position_key    VARCHAR(80) NULL,
    datum           DATE NULL,
    beschreibung    VARCHAR(500) NOT NULL DEFAULT '',
    betrag          DECIMAL(12,2) NOT NULL DEFAULT 0,
    bezahlt_von     VARCHAR(200) NOT NULL DEFAULT '',
    rueckerstattet  TINYINT(1) NOT NULL DEFAULT 0,
    datei_rel       VARCHAR(500) NULL,
    datei_name      VARCHAR(255) NULL,
    datei_mime      VARCHAR(100) NULL,
    datei_groesse   INT UNSIGNED NULL,
    created_by      INT UNSIGNED NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_beleg_nr (budget_id, nr),
    CONSTRAINT fk_beleg_budget FOREIGN KEY (budget_id) REFERENCES budgets(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS vorlagen (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name            VARCHAR(200) NOT NULL,
    beschreibung    TEXT NULL,
    inhalt          LONGTEXT NOT NULL,
    created_by      INT UNSIGNED NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS verlauf (
    id              INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    budget_id       INT UNSIGNED NULL,
    user_id         INT UNSIGNED NULL,
    aktion          VARCHAR(50) NOT NULL,
    details         TEXT NULL,
    created_at      DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    KEY idx_verlauf_budget (budget_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
