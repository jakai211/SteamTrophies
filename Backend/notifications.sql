-- table for the wishlist alerts 
CREATE TABLE IF NOT EXISTS notifications (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    app_id INT UNSIGNED NOT NULL,
    message VARCHAR(600) NOT NULL,
    created_at BIGINT NOT NULL,
    is_read BOOLEAN NOT NULL DEFAULT FALSE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    FOREIGN KEY (app_id) REFERENCES games(app_id)
) DEFAULT CHARSET=utf8mb4;