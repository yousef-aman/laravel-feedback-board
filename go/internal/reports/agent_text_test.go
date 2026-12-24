package reports_test

import (
	"strings"
	"testing"

	"github.com/yousef-aman/laravel-feedback-board/go/internal/reports"
)

const shop = "https://shop.test"

func TestOrdinaryTextsOfAgents(t *testing.T) {
	for _, text := range []string{
		"The save button is fixed. Try it now.", "تم إصلاح زر الحفظ. جرّب الآن.", "Fixed in v1.2", "Files up to 10.5 MB work",
		"e.g. this one", "Open https://shop.test/orders and try again.", "Line one\nLine two", "HTTPS://Shop.test/orders",
		"Open (https://shop.test/orders).", "تم الإصلاح،جرّب الآن؟", "Cost is 3.50, not 4.00", "i.e. fixed",
		"Fixed in v1.2.3", "Version 2.0.1 is out", "Costs 3.50", "see item 3.2.1.", "U.S.A", "a.m.", "Note: done", "Time:10:30",
		"تم إصلاح الزر. جرّب الآن، وإذا بقيت المشكلة أخبرنا؟",
		// Persian, Hindi, Khmer and an emoji are written with joiners.
		"مشکل حل شد و فاکتور درست نمایش داده می\u200Cشود. نسخهٔ 1.2 را امتحان کنید.",
		"समस्या ठीक हो गई है। पक्\u200Dका देख लें।",
		"បញ្ហា\u200Bត្រូវ\u200Bបាន\u200Bដោះស្រាយ។",
		"Fixed \U0001F468\u200D\U0001F4BB",
		"صفحه را باز می\u200Cکنید: https://shop.test/orders",
	} {
		if got, err := reports.AgentText(text, shop, 2000); got != text || err != nil {
			t.Errorf("%q became %q, with the problem %v", text, got, err)
		}
	}
}

func TestTextsOfAgentsAreTidied(t *testing.T) {
	if got, err := reports.AgentText("  a\r\nb\rc \n", shop, 5); got != "a\nb\nc" || err != nil {
		t.Errorf("got %q and %v", got, err)
	}
}

func TestTextsOfAgentsThatAreRefused(t *testing.T) {
	const (
		empty   = "The reply is empty."
		long    = "The reply is too long: at most 2000 characters."
		hidden  = "The reply must be plain text without direction control characters."
		outside = "The reply must not contain links or addresses outside this app."
	)
	for want, texts := range map[string][]string{
		empty: {"", "  \n ", "\u200C \u200B"},
		long:  {strings.Repeat("ب", 2001)},
		hidden: {
			"fixed \u202Emoc.live", "fixed \u202Amoc.live", "fixed \u2066moc.live", "fixed \u2069moc.live", "fixed \u200Fmoc.live",
			"fixed \u00ADmoc.live", "fixed \u2060moc.live", "fixed \uFEFFmoc.live",
			"evil\u00AD.com", "evil.\u2060com", "evil.\uFEFFcom", "evil\u200C.\u2060com",
		},
		outside: {
			"Open http://evil.test now", "See https://evil.test/x", "HTTPS://EVIL.TEST", "go to www.evil.test",
			"visit evil.test/path", "visit evil.com", "[here](https://evil.test)", "mailto:a@b.co", "write to a@b.co",
			"See https://evil.test.", "See (https://evil.test)", "https://shop.test:8443/x", "https://admin.shop.test/x",
			"https://shop.test.evil.test/x", "http://shop.test/orders", "ftp://shop.test/file",
			"VISIT EVIL.COM", "Note:evil.com", "see <evil.test>", "x=https://evil.test", "https://user@shop.test/x",
			"//evil.test/x", `see "evil.test", ok`, "زوروا evil.test،", "see config.json",
			"Done.Then retry", "تم.جرب", "evil.Com", "Evil.Com/x", "пример.рф", "مثال.السعودية", "xn--e1afmkfd.xn--p1ai",
			"evil\u3002com", "evil\uFF0Ecom", "evil\uFF61com", "evil\u06D4com", "1.2.3.4", "1.2.3.4/x", "1.2.3.4:8080",
			"http://[::1]/x", "javascript:alert(1)", "data:text/html,x", "tel:+966500000000", "sms:123", "JavaScript:alert(1)",
			"https\uFF1A//evil.test", `https://shop.test\@evil.test`, "https://shop.test and https://evil.test",
			// A joiner hides these addresses.
			"evil\u200B.com", "evil.\u200Bcom", "evil.\u200Ccom", "evil.\u200Dcom", "evil.c\u200Com",
			"w\u200Cww.evil", "a@\u200Db.co", "https:/\u200B/evil.test", "https://shop\u200C.test/orders", "java\u200Cscript:alert(1)",
		},
	} {
		for _, text := range texts {
			if got, err := reports.AgentText(text, shop, 2000); err != reports.Problem(want) {
				t.Errorf("%q became %q, with the problem %v, want %q", text, got, err, want)
			}
		}
	}
	if _, err := reports.AgentText("https:///orders", "", 2000); err == nil {
		t.Error("an app without an address of its own takes a link without a host")
	}
}

func TestTheLengthOfAnAgentsTextIsInCharacters(t *testing.T) {
	if _, err := reports.AgentText(strings.Repeat("ب", 2000), shop, 2000); err != nil {
		t.Error(err)
	}
}
