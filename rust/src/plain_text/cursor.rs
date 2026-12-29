use std::borrow::Cow;

const TAB: usize = 4;

// A place in a line, counted in columns: a tab goes to the next multiple of four, and a block may
// take only a part of it.
#[derive(Clone, Copy)]
pub struct Cursor<'a> {
    line: &'a str,
    at: usize,
    column: usize,
    inside_tab: bool,
}

impl<'a> Cursor<'a> {
    pub fn new(line: &'a str) -> Self {
        Self {
            line,
            at: 0,
            column: 0,
            inside_tab: false,
        }
    }

    pub fn line(&self) -> &'a str {
        self.line
    }

    // From the first character that is not blank.
    pub fn text(&self) -> &'a str {
        self.line[self.at..].trim_start_matches([' ', '\t'])
    }

    pub fn is_blank(&self) -> bool {
        self.text().is_empty()
    }

    pub fn indent(&self) -> usize {
        let blanks = self.line.len() - self.at - self.text().len();
        let end = self.line[self.at..self.at + blanks]
            .bytes()
            .fold(self.column, |column, byte| match byte {
                b'\t' => next_stop(column),
                _ => column + 1,
            });

        end - self.column
    }

    pub fn is_indented(&self) -> bool {
        self.indent() >= TAB
    }

    pub fn skip_blanks(&mut self) {
        self.skip_columns(self.indent());
    }

    // At most this many, and only while there is a blank.
    pub fn skip_columns(&mut self, mut columns: usize) {
        while columns > 0 {
            let width = match self.line.as_bytes().get(self.at) {
                Some(b'\t') => next_stop(self.column) - self.column,
                Some(b' ') => 1,
                _ => return,
            };
            self.inside_tab = width > columns;
            self.column += width.min(columns);
            self.at += usize::from(!self.inside_tab);
            columns -= width.min(columns);
        }
    }

    // Past a marker, whose characters are one byte and one column each.
    pub fn skip_marker(&mut self, length: usize) {
        self.skip_blanks();
        self.at += length;
        self.column += length;
    }

    pub fn rest(&self) -> Cow<'a, str> {
        if !self.inside_tab {
            return self.line[self.at..].into();
        }

        let left = next_stop(self.column) - self.column;
        format!("{}{}", " ".repeat(left), &self.line[self.at + 1..]).into()
    }
}

fn next_stop(column: usize) -> usize {
    column + TAB - column % TAB
}
