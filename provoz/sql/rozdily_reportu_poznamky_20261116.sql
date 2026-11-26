-- Spolecne poznamky k polozkam rozdilu reportu; bez vazby na mesic nebo pobocku.
-- Databazi vybira uzivatel. Kazde ulozeni prida novy prispevek, starsi se neprepisuji.
CREATE TABLE IF NOT EXISTS report_rozdily_poznamky (
 id_poznamky BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
 polozka VARCHAR(80) NOT NULL,
 id_user INT UNSIGNED NOT NULL,
 autor VARCHAR(255) NOT NULL,
 zadano DATETIME NOT NULL,
 obsah MEDIUMTEXT NOT NULL,
 pozadavek CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
 PRIMARY KEY(id_poznamky),
 KEY idx_rr_poznamky(polozka,id_poznamky),
 UNIQUE KEY uq_rr_pozadavek(id_user,pozadavek)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
