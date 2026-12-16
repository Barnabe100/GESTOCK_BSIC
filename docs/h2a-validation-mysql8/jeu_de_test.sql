-- GESTOK H2a : jeu de test contrôlé (base de test isolée gestok_h2a_validation, MySQL 8).
-- Exécuté par le compte de PRÉPARATION, avant le diagnostic. Dates relatives au jour d'exécution.
-- Règle de signe (MouvementStock::variation) : ENTREE +, SORTIE/REBUT −, AJUSTEMENT + ou − selon sens,
-- ancien AJUSTEMENT sans sens = 0.
SET NAMES utf8mb4;
INSERT INTO categories (libelle, archiver, created_at, updated_at) VALUES ('Validation H2a', 0, NOW(), NOW());
SET @cat = LAST_INSERT_ID();

INSERT INTO articles (code, libelle, prix_unitaire, stock_initial, stock_disponible, stock_securite, archiver, categorie_id, created_at, updated_at) VALUES
 ('S01', 'Article sans mouvement',                    100,  0,  0, 1, 0, @cat, NOW(), NOW()),
 ('S02', 'Stock initial sans mouvement',              100,  8,  8, 1, 0, @cat, NOW(), NOW()),
 ('S03', 'Réception et livraison normales',           100,  0, 13, 1, 0, @cat, NOW(), NOW()),
 ('S04', 'Ajustement positif',                        100, 10, 14, 1, 0, @cat, NOW(), NOW()),
 ('S05', 'Ajustement négatif',                        100, 10,  7, 1, 0, @cat, NOW(), NOW()),
 ('S06', 'Disponible différent du registre',          100,  5, 15, 1, 0, @cat, NOW(), NOW()),
 ('S07', 'Disponible négatif',                        100,  0, -3, 1, 0, @cat, NOW(), NOW()),
 ('S08', 'Stock initial négatif',                     100, -6,  4, 1, 0, @cat, NOW(), NOW()),
 ('S09', 'Registre négatif à un moment puis rétabli', 100,  2,  7, 1, 0, @cat, NOW(), NOW()),
 ('S10', 'Mouvement sans date',                       100,  5,  8, 1, 0, @cat, NOW(), NOW()),
 ('S11', 'Mouvement futur',                           100,  5, 11, 1, 0, @cat, NOW(), NOW()),
 ('S12', 'Ancien ajustement sans sens',               100,  5,  5, 1, 0, @cat, NOW(), NOW()),
 ('S13', 'Registre négatif actuel',                   100,  0,  0, 1, 0, @cat, NOW(), NOW());

-- Mouvements (aucune origine : jeu de test ; l'origine n'intervient pas dans le diagnostic).
INSERT INTO mouvement_stocks (article_id, type, sens, quantite, prix_unitaire, motif, date_mouvement, created_at, updated_at)
SELECT a.id, m.type, m.sens, m.quantite, m.prix, m.motif, m.date_mouvement, NOW(), NOW()
FROM articles a JOIN (
          SELECT 'S03' code, 'ENTREE' type, NULL sens, 20 quantite, 100 prix, 'Réception' motif, CURDATE() - INTERVAL 10 DAY date_mouvement
UNION ALL SELECT 'S03', 'SORTIE', NULL, 7, NULL, 'Livraison', CURDATE() - INTERVAL 5 DAY
UNION ALL SELECT 'S04', 'AJUSTEMENT', '+', 4, NULL, 'Surplus d''inventaire', CURDATE() - INTERVAL 2 DAY
UNION ALL SELECT 'S05', 'AJUSTEMENT', '-', 3, NULL, 'Manque d''inventaire', CURDATE() - INTERVAL 2 DAY
UNION ALL SELECT 'S06', 'ENTREE', NULL, 5, 100, 'Réception', CURDATE() - INTERVAL 6 DAY
UNION ALL SELECT 'S08', 'ENTREE', NULL, 10, 100, 'Réception', CURDATE() - INTERVAL 8 DAY
UNION ALL SELECT 'S09', 'SORTIE', NULL, 5, NULL, 'Livraison', CURDATE() - INTERVAL 7 DAY
UNION ALL SELECT 'S09', 'ENTREE', NULL, 10, 100, 'Réception', CURDATE() - INTERVAL 3 DAY
UNION ALL SELECT 'S10', 'ENTREE', NULL, 3, 100, 'Réception sans date', NULL
UNION ALL SELECT 'S11', 'ENTREE', NULL, 6, 100, 'Réception future', CURDATE() + INTERVAL 15 DAY
UNION ALL SELECT 'S12', 'AJUSTEMENT', NULL, 9, NULL, 'Ancien ajustement sans sens', CURDATE() - INTERVAL 1 DAY
UNION ALL SELECT 'S13', 'ENTREE', NULL, 2, 100, 'Réception', CURDATE() - INTERVAL 5 DAY
UNION ALL SELECT 'S13', 'SORTIE', NULL, 6, NULL, 'Livraison', CURDATE() - INTERVAL 2 DAY
) m ON m.code = a.code
ORDER BY a.id, m.date_mouvement IS NULL, m.date_mouvement;
