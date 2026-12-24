package agents

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"errors"
	"fmt"
	"time"

	"go.laravel.com/cache"
	"go.laravel.com/date"
	"go.laravel.com/db"
	"go.laravel.com/model"
	"go.laravel.com/str"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/models"
	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

// MaxKeys is the most keys of one developer.
const MaxKeys = 10

var ErrTooManyKeys = errors.New("agents: the developer has as many keys as one may have")

// IssueKey returns the text of the new key too, which is stored nowhere. While another key of the same developer is
// being created, it waits, and gives a [cache.LockTimeoutError] in the end.
func IssueKey(ctx context.Context, owner models.UserRef, name string, level models.Level) (*models.AgentKey, string, error) {
	plain := "fbk_" + str.Random(48)
	key := &models.AgentKey{Owner: owner, Name: name, KeyHash: hash(plain), Level: level}

	lock := cache.Lock(fmt.Sprintf("feedback-board:agent-keys:%s:%s", owner.Type, owner.ID), 10*time.Second)
	err := lock.BlockRun(ctx, 5*time.Second, func(ctx context.Context) error {
		owned, err := ownedBy(owner).Count(db.Writer(ctx))
		if err != nil {
			return err
		}
		if owned >= MaxKeys {
			return ErrTooManyKeys
		}

		return model.Create(ctx, key)
	})
	if err != nil {
		return nil, "", fmt.Errorf("agents: issuing a key for %s: %w", owner.ID, err)
	}

	return key, plain, nil
}

// KeysOf has the newest first.
func KeysOf(ctx context.Context, owner models.UserRef) ([]models.AgentKey, error) {
	keys, err := ownedBy(owner).OrderByDesc("created_at").OrderByDesc("id").Get(ctx)
	if err != nil {
		return nil, fmt.Errorf("agents: finding the keys of %s: %w", owner.ID, err)
	}

	return keys, nil
}

// RevokeKey leaves the keys of other developers alone. What was approved through the key is a draft again.
func RevokeKey(ctx context.Context, replies reports.PreparedReplies, owner models.UserRef, id int64) error {
	revoked, err := ownedBy(owner).WhereEq("id", id).Delete(ctx)
	if err != nil {
		return fmt.Errorf("agents: revoking key %d: %w", id, err)
	}
	if revoked == 0 {
		return nil
	}
	_, err = replies.ReturnToDraft(ctx, id)

	return err
}

func ownedBy(owner models.UserRef) *model.Builder[models.AgentKey] {
	return model.Query[models.AgentKey]().WhereEq("owner", owner)
}

func findKey(ctx context.Context, plain string) (models.AgentKey, error) {
	return model.Query[models.AgentKey]().WhereEq("key_hash", hash(plain)).First(ctx)
}

// touch saves the time of the last request, but not for each one of many.
func touch(ctx context.Context, key *models.AgentKey) error {
	now := date.Now(ctx)
	if key.LastUsedAt != nil && now.Sub(*key.LastUsedAt) < time.Minute {
		return nil
	}

	return model.Update(ctx, key, db.Values{"last_used_at": now})
}

func hash(plain string) string {
	sum := sha256.Sum256([]byte(plain))

	return hex.EncodeToString(sum[:])
}
