use super::{
    cursor::Cursor,
    html::HtmlBlock,
    links::References,
    starts::{Marker, Start},
};

const DEEPEST_BLOCK: usize = 20;

pub enum Block {
    // A paragraph or a heading.
    Text(String),
    // Code and HTML, whose signs have no meaning, and a line across, which says nothing.
    Literal(String),
    Quote(Vec<Block>),
    List {
        first: Option<u64>,
        items: Vec<Vec<Block>>,
    },
    // Rows of cells.
    Table(Vec<Vec<String>>),
}

pub fn read(markdown: &str) -> (Vec<Block>, References) {
    let mut reader = Reader {
        open: vec![Open::new(Kind::Document)],
        references: References::new(markdown.len()),
    };
    let markdown = markdown
        .strip_prefix('\u{FEFF}')
        .unwrap_or(markdown)
        .replace("\r\n", "\n")
        .replace('\r', "\n")
        .replace('\0', "\u{FFFD}");
    for line in markdown.lines() {
        reader.line(line);
    }
    reader.close_to(1);

    (reader.open.remove(0).children, reader.references)
}

struct Reader {
    // The document, and each open block inside the one before it.
    open: Vec<Open>,
    references: References,
}

struct Open {
    kind: Kind,
    children: Vec<Block>,
}

pub enum Kind {
    Document,
    Quote,
    List {
        marker: Marker,
        first: Option<u64>,
        items: Vec<Vec<Block>>,
    },
    Item {
        indent: usize,
    },
    Paragraph(String),
    Table {
        columns: usize,
        rows: Vec<Vec<String>>,
    },
    Fence {
        mark: char,
        length: usize,
        indent: usize,
        // The first is the name of the language.
        lines: Vec<String>,
    },
    Indented(Vec<String>),
    Html {
        block: HtmlBlock,
        lines: Vec<String>,
        ended: bool,
    },
}

enum Next {
    Inside,
    Outside,
    End,
}

impl Reader {
    fn line(&mut self, line: &str) {
        let mut cursor = Cursor::new(line);

        let mut inside = 1;
        while let Some(block) = self.open.get(inside) {
            let is_empty = block.children.is_empty() && inside + 1 == self.open.len();
            match block.kind.next(&mut cursor, is_empty) {
                Next::Inside => inside += 1,
                Next::Outside => break,
                Next::End => return self.close_to(inside),
            }
        }

        let mut started = false;
        while !cursor.is_blank()
            && inside <= DEEPEST_BLOCK
            && let Some(start) = self.start(inside, &mut cursor)
        {
            self.close_to(inside);
            if !self.begin(start, &cursor) {
                return;
            }
            started = true;
            inside = self.open.len();
        }

        self.text(inside, started, cursor);
    }

    fn start(&self, inside: usize, cursor: &mut Cursor<'_>) -> Option<Start> {
        let last = &self.open[inside - 1];
        let paragraph = match &last.kind {
            Kind::Paragraph(text) => Some(text.as_str()),
            kind if kind.is_container() => None,
            _ => return None,
        };

        Start::at(cursor, paragraph, &self.last().kind)
    }

    // Whether the rest of the line can begin one more block.
    fn begin(&mut self, start: Start, cursor: &Cursor<'_>) -> bool {
        match start {
            Start::Quote => self.open(Kind::Quote),
            Start::Item {
                marker,
                number,
                indent,
            } => {
                if !matches!(&self.last().kind, Kind::List { marker: open, .. } if *open == marker)
                {
                    self.open(Kind::List {
                        marker,
                        first: number,
                        items: Vec::new(),
                    });
                }
                self.open(Kind::Item { indent });
            }
            Start::Line(block) => {
                self.add(block);
                return false;
            }
            Start::Lines(kind) => {
                self.open(kind);
                self.last_mut().push(&cursor.rest());
                return false;
            }
            Start::Underline => {
                let heading = self.take_paragraph();
                self.add(Block::Text(heading));
                return false;
            }
            Start::Table(columns) => {
                let paragraph = self.take_paragraph();
                let (before, header) = paragraph.rsplit_once('\n').unwrap_or(("", &paragraph));
                self.add(Block::Text(before.to_owned()));
                self.open(Kind::Table {
                    columns,
                    rows: vec![cells(header)],
                });
                return false;
            }
        }

        true
    }

    fn text(&mut self, inside: usize, started: bool, mut cursor: Cursor<'_>) {
        if !started && !cursor.is_blank() && self.last().kind.takes_any_line() {
            cursor.skip_blanks();
            return self.last_mut().push(&cursor.rest());
        }

        self.close_to(inside);

        if !self.last().kind.is_container() {
            self.last_mut().push(&cursor.rest());
        } else if !cursor.is_blank() {
            cursor.skip_blanks();
            self.open(Kind::Paragraph(cursor.rest().into_owned()));
        }
    }

    fn last(&self) -> &Open {
        self.open.last().expect("the document stays open")
    }

    fn last_mut(&mut self) -> &mut Open {
        self.open.last_mut().expect("the document stays open")
    }

    fn open(&mut self, kind: Kind) {
        while !self.last().kind.can_hold(&kind) {
            self.close();
        }
        self.open.push(Open::new(kind));
    }

    fn add(&mut self, block: Block) {
        while !self.last().kind.is_container() || matches!(self.last().kind, Kind::List { .. }) {
            self.close();
        }
        self.last_mut().children.push(block);
    }

    fn close_to(&mut self, count: usize) {
        while self.open.len() > count {
            self.close();
        }
    }

    fn close(&mut self) {
        let Some(Open { kind, children }) = self.open.pop() else {
            return;
        };
        let parent = self.last_mut();

        let block = match kind {
            Kind::Document | Kind::Quote => Block::Quote(children),
            Kind::Item { .. } => {
                if let Kind::List { items, .. } = &mut parent.kind {
                    items.push(children);
                }
                return;
            }
            Kind::List { first, items, .. } => Block::List { first, items },
            Kind::Paragraph(text) => Block::Text(self.references.take(&text).to_owned()),
            Kind::Table { rows, .. } => Block::Table(rows),
            Kind::Fence { lines, .. } => {
                Block::Literal(lines.get(1..).unwrap_or_default().join("\n"))
            }
            Kind::Indented(lines) | Kind::Html { lines, .. } => Block::Literal(lines.join("\n")),
        };
        self.last_mut().children.push(block);
    }

    fn take_paragraph(&mut self) -> String {
        match self.open.pop() {
            Some(Open {
                kind: Kind::Paragraph(text),
                ..
            }) => self.references.take(&text).to_owned(),
            _ => String::new(),
        }
    }
}

impl Open {
    fn new(kind: Kind) -> Self {
        Self {
            kind,
            children: Vec::new(),
        }
    }

    fn push(&mut self, line: &str) {
        match &mut self.kind {
            Kind::Paragraph(text) => {
                text.push('\n');
                text.push_str(line);
            }
            Kind::Table { columns, rows } => {
                let mut row = cells(line);
                row.truncate(*columns);
                rows.push(row);
            }
            Kind::Html {
                block,
                lines,
                ended,
            } => {
                *ended = block.ends_with(line);
                lines.push(line.to_owned());
            }
            Kind::Fence { lines, .. } | Kind::Indented(lines) => lines.push(line.to_owned()),
            Kind::Document | Kind::Quote | Kind::List { .. } | Kind::Item { .. } => {}
        }
    }
}

impl Kind {
    // Whether the line belongs to this block. Takes the marks of the block from it.
    fn next(&self, cursor: &mut Cursor<'_>, is_empty: bool) -> Next {
        let blank = cursor.is_blank();
        let goes_on = match self {
            Self::Document | Self::List { .. } => true,
            Self::Quote => {
                let marked = !cursor.is_indented() && cursor.text().starts_with('>');
                if marked {
                    cursor.skip_marker(1);
                    cursor.skip_columns(1);
                }
                marked
            }
            Self::Item { .. } if blank => !is_empty,
            Self::Item { indent } => {
                let inside = cursor.indent() >= *indent;
                if inside {
                    cursor.skip_columns(*indent);
                }
                inside
            }
            Self::Paragraph(_) => !blank,
            Self::Table { .. } => cursor.line().contains('|'),
            Self::Fence {
                mark,
                length,
                indent,
                ..
            } => {
                let text = cursor.text().trim_end_matches([' ', '\t']);
                if !cursor.is_indented()
                    && text.len() >= *length
                    && text.trim_start_matches(*mark).is_empty()
                {
                    return Next::End;
                }
                cursor.skip_columns(*indent);
                true
            }
            Self::Indented(_) => {
                let inside = blank || cursor.is_indented();
                if inside {
                    cursor.skip_columns(4);
                }
                inside
            }
            Self::Html { block, ended, .. } => !ended && !(blank && block.ends_with_a_blank_line()),
        };

        if goes_on { Next::Inside } else { Next::Outside }
    }

    fn is_container(&self) -> bool {
        matches!(
            self,
            Self::Document | Self::Quote | Self::List { .. } | Self::Item { .. }
        )
    }

    // Also a line without the marks of the blocks around it.
    pub fn takes_any_line(&self) -> bool {
        matches!(self, Self::Paragraph(_) | Self::Table { .. })
    }

    fn can_hold(&self, child: &Self) -> bool {
        let item = matches!(child, Self::Item { .. });

        match self {
            Self::List { .. } => item,
            _ => self.is_container() && !item,
        }
    }
}

pub fn cells(row: &str) -> Vec<String> {
    let row = row.trim_ascii();
    let mut cells = vec![String::new()];
    let mut characters = row.strip_prefix('|').unwrap_or(row).chars().peekable();

    while let Some(character) = characters.next() {
        if character == '|' {
            cells.push(String::new());
            continue;
        }
        // `\|` does not end the cell.
        let character = match character {
            '\\' => characters.next_if_eq(&'|').unwrap_or('\\'),
            _ => character,
        };
        if let Some(cell) = cells.last_mut() {
            cell.push(character);
        }
    }

    cells.pop_if(|last| last.is_empty());

    cells
}
