-- テスト用の DB。名前は必ず `_test` で終える（設計書 §16-4）。
-- この SQL は DB の入れ物を最初に作るときに 1 回だけ流れる。
CREATE DATABASE IF NOT EXISTS hirutasu_test CHARACTER SET utf8mb4 COLLATE utf8mb4_0900_ai_ci;
GRANT ALL PRIVILEGES ON hirutasu_test.* TO 'hirutasu'@'%';
