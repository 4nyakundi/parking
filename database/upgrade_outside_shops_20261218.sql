-- Add the outside shop directory without overwriting existing destinations.
INSERT INTO `destinations` (`name`, `floor_level`, `category`, `sort_order`) VALUES
    ('Jokate', 'Outside Shops', 'Outside Shops', 701),
    ('Tawakal', 'Outside Shops', 'Outside Shops', 702),
    ('Speaker', 'Outside Shops', 'Outside Shops', 703),
    ('Plan IT', 'Outside Shops', 'Outside Shops', 704),
    ('Best Deals Electornic', 'Outside Shops', 'Outside Shops', 705),
    ('Oraimo', 'Outside Shops', 'Outside Shops', 706),
    ('Seemax Plaza', 'Outside Shops', 'Outside Shops', 707),
    ('Top Quality', 'Outside Shops', 'Outside Shops', 708),
    ('City Solar', 'Outside Shops', 'Outside Shops', 709),
    ('Al Rahma Elecetronics', 'Outside Shops', 'Outside Shops', 710),
    ('Anmar Electronics', 'Outside Shops', 'Outside Shops', 711),
    ('Itel Mombasa', 'Outside Shops', 'Outside Shops', 712),
    ('Pwani Mobile', 'Outside Shops', 'Outside Shops', 713),
    ('Abasheikh Electronics', 'Outside Shops', 'Outside Shops', 714),
    ('City Gate', 'Outside Shops', 'Outside Shops', 715),
    ('Excelent Electronics', 'Outside Shops', 'Outside Shops', 716),
    ('Specious Phone', 'Outside Shops', 'Outside Shops', 717),
    ('Zacks Electronic', 'Outside Shops', 'Outside Shops', 718),
    ('Akhan Electronics', 'Outside Shops', 'Outside Shops', 719),
    ('Amaya', 'Outside Shops', 'Outside Shops', 720)
ON DUPLICATE KEY UPDATE `id` = `id`;
