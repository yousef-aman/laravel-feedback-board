package contract

import (
	"time"

	"go.laravel.com/date"
)

// data is scenario.json.
type data struct {
	Now time.Time `json:"now"`
	App struct {
		Name   string `json:"name"`
		URL    string `json:"url"`
		Locale string `json:"locale"`
	} `json:"app"`
	Settings struct {
		Attachments struct {
			MaxFiles   int      `json:"max_files"`
			MaxKB      int      `json:"max_kb"`
			Extensions []string `json:"extensions"`
		} `json:"attachments"`
		Agents struct {
			HighestLevel string `json:"highest_level"`
		} `json:"agents"`
	} `json:"settings"`
	People          []personRow        `json:"people"`
	Reports         []reportRow        `json:"reports"`
	Comments        []commentRow       `json:"comments"`
	Attachments     []attachmentRow    `json:"attachments"`
	Activities      []activityRow      `json:"activities"`
	Labels          []labelRow         `json:"labels"`
	Members         []memberRow        `json:"members"`
	Checklists      []checklistRow     `json:"checklists"`
	AgentKeys       []agentKeyRow      `json:"agent_keys"`
	PreparedReplies []preparedReplyRow `json:"prepared_replies"`
	Reads           []readRow          `json:"reads"`
}

type personRow struct {
	Key       string `json:"key"`
	Name      string `json:"name"`
	Email     string `json:"email"`
	Developer bool   `json:"developer"`
}

type reportRow struct {
	ID          int64      `json:"id"`
	Key         string     `json:"key"`
	Type        string     `json:"type"`
	Status      string     `json:"status"`
	Priority    *string    `json:"priority"`
	Title       string     `json:"title"`
	Description *string    `json:"description"`
	Format      *string    `json:"description_format"`
	EditedAt    *time.Time `json:"edited_at"`
	DueOn       *date.Date `json:"due_on"`
	Reporter    string     `json:"reporter"`
	Assignee    string     `json:"assignee"`
	CreatedAt   time.Time  `json:"created_at"`
	ResolvedAt  *time.Time `json:"resolved_at"`
	ActivityAt  time.Time  `json:"activity_at"`
	ReadAt      *time.Time `json:"read_at"`
	Answer      *string    `json:"answer"`
	AnsweredAt  *time.Time `json:"answered_at"`
	PullRequest string     `json:"pull_request"`
	Context     struct {
		PageURL      string `json:"page_url"`
		Browser      string `json:"browser"`
		Locale       string `json:"locale"`
		Route        string `json:"route"`
		Code         string `json:"code"`
		FrontendFile string `json:"frontend_file"`
		AppVersion   string `json:"app_version"`
	} `json:"context"`
}

type commentRow struct {
	ID        int64      `json:"id"`
	Report    int64      `json:"report"`
	Author    string     `json:"author"`
	Role      string     `json:"role"`
	Internal  bool       `json:"internal"`
	Body      string     `json:"body"`
	Format    *string    `json:"body_format"`
	EditedAt  *time.Time `json:"edited_at"`
	CreatedAt time.Time  `json:"created_at"`
}

type attachmentRow struct {
	ID        int64     `json:"id"`
	Report    int64     `json:"report"`
	Comment   *int64    `json:"comment"`
	Name      string    `json:"name"`
	MIME      string    `json:"mime"`
	Size      int64     `json:"size"`
	InlineKey *string   `json:"inline_key"`
	CreatedAt time.Time `json:"created_at"`
}

type activityRow struct {
	ID        int64     `json:"id"`
	Report    int64     `json:"report"`
	Actor     string    `json:"actor"`
	Action    string    `json:"action"`
	From      *string   `json:"from"`
	To        *string   `json:"to"`
	Assignee  string    `json:"assignee"`
	Member    string    `json:"member"`
	Comment   int64     `json:"comment"`
	CreatedAt time.Time `json:"created_at"`
}

type labelRow struct {
	ID      int64   `json:"id"`
	Name    string  `json:"name"`
	Color   string  `json:"color"`
	Reports []int64 `json:"reports"`
}

type memberRow struct {
	Report int64  `json:"report"`
	Person string `json:"person"`
}

type checklistRow struct {
	ID     int64  `json:"id"`
	Report int64  `json:"report"`
	Title  string `json:"title"`
	// Tasks are in their order on the list, which is not that of their ids.
	Tasks []struct {
		ID   int64  `json:"id"`
		Text string `json:"text"`
		Done bool   `json:"done"`
	} `json:"tasks"`
}

type agentKeyRow struct {
	ID         int64      `json:"id"`
	Owner      string     `json:"owner"`
	Name       string     `json:"name"`
	Level      string     `json:"level"`
	CreatedAt  time.Time  `json:"created_at"`
	LastUsedAt *time.Time `json:"last_used_at"`
}

type preparedReplyRow struct {
	ID      int64  `json:"id"`
	Report  int64  `json:"report"`
	State   string `json:"state"`
	Outcome string `json:"outcome"`
	Body    string `json:"body"`
	Key     int64  `json:"key"`
	Image   *struct {
		Name string `json:"name"`
		MIME string `json:"mime"`
		Size int64  `json:"size"`
	} `json:"image"`
	ApprovedBy string     `json:"approved_by"`
	ApprovedAt *time.Time `json:"approved_at"`
	SentAt     *time.Time `json:"sent_at"`
	Comment    *int64     `json:"comment"`
	CreatedAt  time.Time  `json:"created_at"`
}

type readRow struct {
	Reader string    `json:"reader"`
	Report *int64    `json:"report"`
	ReadAt time.Time `json:"read_at"`
}
