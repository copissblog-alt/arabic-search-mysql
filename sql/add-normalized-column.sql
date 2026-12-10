ALTER TABLE `posts`
  ADD COLUMN `title_norm` VARCHAR(255) AS (
    REGEXP_REPLACE(REGEXP_REPLACE(REGEXP_REPLACE(REGEXP_REPLACE(`title`,
      '[\\x{0622}\\x{0623}\\x{0625}\\x{0671}]', CHAR(0xD8A7 USING utf8mb4)),
      '\\x{0629}', CHAR(0xD987 USING utf8mb4)),
      '\\x{0649}', CHAR(0xD98A USING utf8mb4)),
      '[\\x{064B}-\\x{065F}\\x{0640}]', '')
  ) STORED,
  ADD FULLTEXT KEY `ft_title_norm` (`title_norm`);