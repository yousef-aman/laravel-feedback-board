use std::sync::LazyLock;

use regex::Regex;

static SIGN: LazyLock<Regex> =
    LazyLock::new(|| Regex::new(r"[\p{P}\p{S}]").expect("the pattern is a constant"));

// A row of `*`, `_` or `~`. Two of them take the same number of signs from each other, and what is
// left stays in the text.
pub struct Run {
    pub place: usize,
    sign: char,
    length: usize,
    left: usize,
    opens: bool,
    closes: bool,
}

pub struct Taken {
    pub place: usize,
    pub signs: usize,
}

impl Run {
    // Nothing, when the signs can neither open nor close.
    pub fn new(
        place: usize,
        sign: char,
        length: usize,
        before: Option<char>,
        after: Option<char>,
    ) -> Option<Self> {
        let begins = !is_blank(after) && (!is_sign(after) || is_blank(before) || is_sign(before));
        let ends = !is_blank(before) && (!is_sign(before) || is_blank(after) || is_sign(after));
        // An underscore inside a word is a part of it.
        let inside = sign == '_' && begins && ends;

        let run = Self {
            place,
            sign,
            length,
            left: length,
            opens: begins && (!inside || is_sign(before)),
            closes: ends && (!inside || is_sign(after)),
        };

        (run.opens || run.closes).then_some(run)
    }

    fn shared_with(&self, closer: &Self) -> usize {
        if !self.opens || self.sign != closer.sign {
            return 0;
        }
        if self.sign == '~' {
            let pair = self.left == closer.left && self.left <= 2;
            return if pair { self.left } else { 0 };
        }

        // `*a**b*` is one text with two stars inside it, and not two texts.
        let inside = (self.closes || closer.opens)
            && !closer.length.is_multiple_of(3)
            && (self.length + closer.length).is_multiple_of(3);

        if inside {
            0
        } else {
            self.left.min(closer.left).min(2)
        }
    }
}

fn is_blank(character: Option<char>) -> bool {
    character.is_none_or(char::is_whitespace)
}

fn is_sign(character: Option<char>) -> bool {
    character.is_some_and(|c| {
        c.is_ascii_punctuation() || (!c.is_ascii() && SIGN.is_match(c.encode_utf8(&mut [0; 4])))
    })
}

// Pairs the runs from this one on, and removes them all.
pub fn pair(runs: &mut Vec<Run>, from: usize) -> Vec<Taken> {
    let mut taken = Vec::new();
    let mut closer = from;

    while closer < runs.len() {
        let opener = (from..closer)
            .rev()
            .filter(|_| runs[closer].closes)
            .map(|opener| (opener, runs[opener].shared_with(&runs[closer])))
            .find(|(_, signs)| *signs > 0);
        let Some((opener, signs)) = opener else {
            closer += 1;
            continue;
        };

        for run in [opener, closer] {
            runs[run].left -= signs;
            taken.push(Taken {
                place: runs[run].place,
                signs,
            });
        }

        runs.drain(opener + 1..closer);
        closer = opener + 1;
        if runs[closer].left == 0 {
            runs.remove(closer);
        }
        if runs[opener].left == 0 {
            runs.remove(opener);
            closer = opener;
        }
    }
    runs.truncate(from);

    taken
}
