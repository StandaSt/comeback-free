-- Odstrani cele zrusene produktove a verzovane reseni MT. Databazi vybira a SQL spousti spravce.
-- Puvodni objednavky, Google reporty a bezny sloupec reporty_is_restia.make_time_prumer_sec zustavaji zachovane.
DROP TABLE IF EXISTS report_mt_produkty;
DROP TABLE IF EXISTS report_mt_historie;
DROP TABLE IF EXISTS report_mt_skupiny;
ALTER TABLE reporty_is_restia
 DROP COLUMN IF EXISTS mt_soucet_sec,
 DROP COLUMN IF EXISTS mt_objednavky_ks,
 DROP COLUMN IF EXISTS mt_vypocet_verze;
