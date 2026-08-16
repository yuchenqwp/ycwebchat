//go:build !js

package store

import (
	"context"
	"database/sql"

	_ "github.com/go-sql-driver/mysql"
)

type sqlStore struct {
	db *sql.DB
}

// NewSQLStore 创建 MySQL 存储实现（传统服务器部署）。
func NewSQLStore(dsn string) (Store, error) {
	db, err := sql.Open("mysql", dsn)
	if err != nil {
		return nil, err
	}
	if err := db.Ping(); err != nil {
		return nil, err
	}
	return &sqlStore{db: db}, nil
}

func (s *sqlStore) Init(ctx context.Context) error {
	stmts := []string{
		`CREATE TABLE IF NOT EXISTS users (
			id BIGINT AUTO_INCREMENT PRIMARY KEY,
			contact VARCHAR(120) NOT NULL UNIQUE,
			password VARCHAR(255) NOT NULL,
			nickname VARCHAR(60) NOT NULL,
			created_at BIGINT NOT NULL,
			last_ip VARCHAR(45),
			last_seen BIGINT,
			reg_ip VARCHAR(45)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4`,
		`CREATE TABLE IF NOT EXISTS messages (
			id BIGINT AUTO_INCREMENT PRIMARY KEY,
			user_id BIGINT NOT NULL,
			type VARCHAR(10) NOT NULL DEFAULT 'text',
			content TEXT,
			recalled TINYINT(1) NOT NULL DEFAULT 0,
			deleted TINYINT(1) NOT NULL DEFAULT 0,
			created_at BIGINT NOT NULL,
			INDEX idx_messages_created (created_at),
			INDEX idx_messages_user (user_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4`,
		`CREATE TABLE IF NOT EXISTS bans (
			id BIGINT AUTO_INCREMENT PRIMARY KEY,
			type VARCHAR(10) NOT NULL,
			target VARCHAR(120) NOT NULL,
			reason VARCHAR(255),
			banned_at BIGINT NOT NULL,
			until BIGINT,
			UNIQUE KEY uq_bans_type_target (type, target),
			KEY idx_bans_until (until)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4`,
		`CREATE TABLE IF NOT EXISTS forbidden_words (
			id BIGINT AUTO_INCREMENT PRIMARY KEY,
			word VARCHAR(120) NOT NULL UNIQUE
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4`,
		`CREATE TABLE IF NOT EXISTS announcements (
			id BIGINT AUTO_INCREMENT PRIMARY KEY,
			content TEXT NOT NULL,
			created_at BIGINT NOT NULL
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4`,
		`CREATE TABLE IF NOT EXISTS friends (
			user_id BIGINT NOT NULL,
			friend_id BIGINT NOT NULL,
			created_at BIGINT NOT NULL,
			PRIMARY KEY (user_id, friend_id),
			KEY idx_friends_friend (friend_id)
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4`,
		`CREATE TABLE IF NOT EXISTS settings (
			key_name VARCHAR(50) PRIMARY KEY,
			value TEXT
		) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4`,
	}
	for _, stmt := range stmts {
		if _, err := s.db.ExecContext(ctx, stmt); err != nil {
			return err
		}
	}
	return nil
}

func (s *sqlStore) All(ctx context.Context, query string, args ...any) ([]Row, error) {
	rows, err := s.db.QueryContext(ctx, query, args...)
	if err != nil {
		return nil, err
	}
	defer rows.Close()

	cols, err := rows.Columns()
	if err != nil {
		return nil, err
	}
	out := []Row{}
	for rows.Next() {
		vals := make([]any, len(cols))
		ptrs := make([]any, len(cols))
		for i := range vals {
			ptrs[i] = &vals[i]
		}
		if err := rows.Scan(ptrs...); err != nil {
			return nil, err
		}
		m := Row{}
		for i, c := range cols {
			switch v := vals[i].(type) {
			case []byte:
				m[c] = string(v)
			case nil:
				m[c] = nil
			default:
				m[c] = v
			}
		}
		out = append(out, m)
	}
	return out, rows.Err()
}

func (s *sqlStore) Exec(ctx context.Context, query string, args ...any) (ExecResult, error) {
	res, err := s.db.ExecContext(ctx, query, args...)
	if err != nil {
		return ExecResult{}, err
	}
	changes, _ := res.RowsAffected()
	lastID, _ := res.LastInsertId()
	return ExecResult{Changes: changes, LastID: lastID}, nil
}

var _ Store = (*sqlStore)(nil)
