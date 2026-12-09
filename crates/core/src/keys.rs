//! Keyboard input as Dusk and WebDriver write it, turned into trusted CDP key events.
//!
//! A sequence is a list of strings and chords. A string is typed as text, unless it is a named
//! key in braces ("{enter}", "{arrow_down}", "{f5}"). WebDriver's key codepoints (U+E000 to
//! U+E03D, as php-webdriver's WebDriverKeys constants hold them) work anywhere in a string.
//! Modifier keys stay down until pressed again, until the end of a chord, or until the end of the
//! sequence, as in WebDriver: ["{shift}", "taylor"] types TAYLOR.

use serde::{Deserialize, Serialize};
use serde_json::{Value, json};

#[derive(Clone, Debug, Serialize, Deserialize)]
#[serde(untagged)]
pub enum Keys {
    Text(String),
    Chord(Vec<String>),
}

const ALT: u32 = 1;
const CONTROL: u32 = 2;
const META: u32 = 4;
const SHIFT: u32 = 8;

const RELEASE: char = '\u{E000}';

#[derive(Clone, Copy)]
struct Key {
    key: &'static str,
    code: &'static str,
    key_code: u32,
    text: Option<&'static str>,
    modifier: u32,
}

const fn key(key: &'static str, code: &'static str, key_code: u32, text: Option<&'static str>) -> Key {
    Key { key, code, key_code, text, modifier: 0 }
}

const fn modifier(key: &'static str, code: &'static str, key_code: u32, modifier: u32) -> Key {
    Key { key, code, key_code, text: None, modifier }
}

const DIGITS: [&str; 10] = ["0", "1", "2", "3", "4", "5", "6", "7", "8", "9"];
const NUMPAD: [&str; 10] = ["Numpad0", "Numpad1", "Numpad2", "Numpad3", "Numpad4", "Numpad5", "Numpad6", "Numpad7", "Numpad8", "Numpad9"];
const FUNCTION: [&str; 12] = ["F1", "F2", "F3", "F4", "F5", "F6", "F7", "F8", "F9", "F10", "F11", "F12"];

/// The WebDriver codepoint for a key name, as Dusk writes it between braces.
fn codepoint(name: &str) -> Option<char> {
    let name = name.to_ascii_lowercase();

    let offset = match name.as_str() {
        "null" => 0x00,
        "cancel" => 0x01,
        "help" => 0x02,
        "backspace" => 0x03,
        "tab" => 0x04,
        "clear" => 0x05,
        "return" => 0x06,
        "enter" => 0x07,
        "shift" | "left_shift" => 0x08,
        "control" | "left_control" => 0x09,
        "alt" | "left_alt" => 0x0A,
        "pause" => 0x0B,
        "escape" => 0x0C,
        "space" => 0x0D,
        "page_up" => 0x0E,
        "page_down" => 0x0F,
        "end" => 0x10,
        "home" => 0x11,
        "arrow_left" | "left" => 0x12,
        "arrow_up" | "up" => 0x13,
        "arrow_right" | "right" => 0x14,
        "arrow_down" | "down" => 0x15,
        "insert" => 0x16,
        "delete" => 0x17,
        "semicolon" => 0x18,
        "equals" => 0x19,
        "multiply" => 0x24,
        "add" => 0x25,
        "separator" => 0x26,
        "subtract" => 0x27,
        "decimal" => 0x28,
        "divide" => 0x29,
        "meta" | "command" => 0x3D,
        _ => {
            if let Some(digit) = name.strip_prefix("numpad").and_then(|n| n.parse::<u32>().ok()).filter(|n| *n < 10) {
                0x1A + digit
            } else if let Some(number) = name.strip_prefix('f').and_then(|n| n.parse::<u32>().ok()).filter(|n| (1..=12).contains(n)) {
                0x30 + number
            } else {
                return None;
            }
        }
    };

    char::from_u32(0xE000 + offset)
}

/// The key a WebDriver codepoint stands for.
fn special(c: char) -> Option<Key> {
    let offset = (c as u32).checked_sub(0xE000)?;

    Some(match offset {
        0x01 => key("Cancel", "Abort", 3, None),
        0x02 => key("Help", "Help", 6, None),
        0x03 => key("Backspace", "Backspace", 8, None),
        0x04 => key("Tab", "Tab", 9, None),
        0x05 => key("Clear", "NumpadClear", 12, None),
        0x06 | 0x07 => key("Enter", "Enter", 13, Some("\r")),
        0x08 => modifier("Shift", "ShiftLeft", 16, SHIFT),
        0x09 => modifier("Control", "ControlLeft", 17, CONTROL),
        0x0A => modifier("Alt", "AltLeft", 18, ALT),
        0x0B => key("Pause", "Pause", 19, None),
        0x0C => key("Escape", "Escape", 27, None),
        0x0D => key(" ", "Space", 32, Some(" ")),
        0x0E => key("PageUp", "PageUp", 33, None),
        0x0F => key("PageDown", "PageDown", 34, None),
        0x10 => key("End", "End", 35, None),
        0x11 => key("Home", "Home", 36, None),
        0x12 => key("ArrowLeft", "ArrowLeft", 37, None),
        0x13 => key("ArrowUp", "ArrowUp", 38, None),
        0x14 => key("ArrowRight", "ArrowRight", 39, None),
        0x15 => key("ArrowDown", "ArrowDown", 40, None),
        0x16 => key("Insert", "Insert", 45, None),
        0x17 => key("Delete", "Delete", 46, None),
        0x18 => key(";", "Semicolon", 186, Some(";")),
        0x19 => key("=", "Equal", 187, Some("=")),
        0x1A..=0x23 => {
            let digit = (offset - 0x1A) as usize;
            key(DIGITS[digit], NUMPAD[digit], 96 + digit as u32, Some(DIGITS[digit]))
        }
        0x24 => key("*", "NumpadMultiply", 106, Some("*")),
        0x25 => key("+", "NumpadAdd", 107, Some("+")),
        0x26 => key(",", "NumpadComma", 108, Some(",")),
        0x27 => key("-", "NumpadSubtract", 109, Some("-")),
        0x28 => key(".", "NumpadDecimal", 110, Some(".")),
        0x29 => key("/", "NumpadDivide", 111, Some("/")),
        0x31..=0x3C => {
            let number = (offset - 0x31) as usize;
            key(FUNCTION[number], FUNCTION[number], 112 + number as u32, None)
        }
        0x3D => modifier("Meta", "MetaLeft", 91, META),
        _ => return None,
    })
}

/// The `Input.dispatchKeyEvent` parameters that type the sequence, in order.
pub(crate) fn events(sequence: &[Keys]) -> Vec<Value> {
    let mut keyboard = Keyboard::default();

    for item in sequence {
        match item {
            Keys::Text(text) => keyboard.type_text(text),
            Keys::Chord(keys) => {
                keys.iter().for_each(|text| keyboard.type_text(text));
                keyboard.release();
            }
        }
    }

    keyboard.release();
    keyboard.events
}

#[derive(Default)]
struct Keyboard {
    events: Vec<Value>,
    held: Vec<Key>,
    modifiers: u32,
}

impl Keyboard {
    fn type_text(&mut self, text: &str) {
        let named = text.strip_prefix('{').and_then(|t| t.strip_suffix('}')).and_then(codepoint);

        match named {
            Some(c) => self.type_char(c),
            None => text.chars().for_each(|c| self.type_char(c)),
        }
    }

    fn type_char(&mut self, c: char) {
        if c == RELEASE {
            return self.release();
        }

        // ChromeDriver types control characters as the keys that make them.
        let c = match c {
            '\n' | '\r' => '\u{E007}',
            '\t' => '\u{E004}',
            '\u{8}' => '\u{E003}',
            _ => c,
        };

        match special(c) {
            Some(key) if key.modifier != 0 => self.toggle(key),
            Some(key) => self.press(key.key, key.code, key.key_code, key.text, None),
            None => self.character(c),
        }
    }

    /// A modifier goes down, or back up if it was already down.
    fn toggle(&mut self, key: Key) {
        if self.modifiers & key.modifier == 0 {
            self.modifiers |= key.modifier;
            self.held.push(key);
            self.push("rawKeyDown", key.key, key.code, key.key_code, None, None);
        } else {
            self.modifiers &= !key.modifier;
            self.held.retain(|held| held.modifier != key.modifier);
            self.push("keyUp", key.key, key.code, key.key_code, None, None);
        }
    }

    fn release(&mut self) {
        while let Some(key) = self.held.pop() {
            self.modifiers &= !key.modifier;
            self.push("keyUp", key.key, key.code, key.key_code, None, None);
        }
    }

    fn character(&mut self, c: char) {
        let text = if self.modifiers & SHIFT != 0 { c.to_uppercase().collect() } else { c.to_string() };
        let upper = c.to_ascii_uppercase();

        let (code, key_code) = match c {
            'a'..='z' | 'A'..='Z' => (format!("Key{upper}"), upper as u32),
            '0'..='9' => (format!("Digit{c}"), c as u32),
            ' ' => ("Space".to_owned(), 32),
            _ => (String::new(), 0),
        };

        // Editing shortcuts are run as commands, so they behave the same on every platform.
        let command = if self.modifiers & (CONTROL | META) != 0 {
            match (upper, self.modifiers & SHIFT != 0) {
                ('A', _) => Some("selectAll"),
                ('C', _) => Some("copy"),
                ('X', _) => Some("cut"),
                ('V', _) => Some("paste"),
                ('Z', false) => Some("undo"),
                ('Z', true) | ('Y', _) => Some("redo"),
                _ => None,
            }
        } else {
            None
        };

        let text = text.as_str();
        self.press(text, &code, key_code, Some(text), command);
    }

    fn press(&mut self, key: &str, code: &str, key_code: u32, text: Option<&str>, command: Option<&str>) {
        // With control, alt or meta down a key is a shortcut, and types nothing.
        let text = text.filter(|_| self.modifiers & (CONTROL | ALT | META) == 0);
        let down = if text.is_some() { "keyDown" } else { "rawKeyDown" };

        self.push(down, key, code, key_code, text, command);
        self.push("keyUp", key, code, key_code, None, None);
    }

    fn push(&mut self, kind: &str, key: &str, code: &str, key_code: u32, text: Option<&str>, command: Option<&str>) {
        let mut event = json!({
            "type": kind,
            "key": key,
            "code": code,
            "windowsVirtualKeyCode": key_code,
            "modifiers": self.modifiers,
        });

        if let Some(text) = text {
            event["text"] = json!(text);
            event["unmodifiedText"] = json!(text);
        }

        if let Some(command) = command {
            event["commands"] = json!([command]);
        }

        self.events.push(event);
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    fn summary(sequence: &[Keys]) -> Vec<String> {
        events(sequence)
            .iter()
            .map(|event| format!("{} {} {}", event["type"].as_str().unwrap(), event["key"].as_str().unwrap(), event["modifiers"]))
            .collect()
    }

    #[test]
    fn types_text_and_named_keys() {
        let events = summary(&[Keys::Text("ab".into()), Keys::Text("{enter}".into())]);

        assert_eq!(events, ["keyDown a 0", "keyUp a 0", "keyDown b 0", "keyUp b 0", "keyDown Enter 0", "keyUp Enter 0"]);
    }

    #[test]
    fn types_control_characters_as_their_keys() {
        let events = summary(&[Keys::Text("a\nb\t".into())]);

        assert_eq!(events, ["keyDown a 0", "keyUp a 0", "keyDown Enter 0", "keyUp Enter 0", "keyDown b 0", "keyUp b 0", "rawKeyDown Tab 0", "keyUp Tab 0"]);
    }

    #[test]
    fn holds_modifiers_for_a_chord() {
        let events = summary(&[Keys::Chord(vec!["{shift}".into(), "x".into()]), Keys::Text("y".into())]);

        assert_eq!(events, ["rawKeyDown Shift 8", "keyDown X 8", "keyUp X 8", "keyUp Shift 0", "keyDown y 0", "keyUp y 0"]);
    }

    #[test]
    fn understands_webdriver_codepoints() {
        let events = summary(&[Keys::Text("\u{E009}a\u{E000}".into())]);

        assert_eq!(events, ["rawKeyDown Control 2", "rawKeyDown a 2", "keyUp a 2", "keyUp Control 0"]);
    }

    #[test]
    fn leaves_braces_that_name_no_key_as_text() {
        assert_eq!(summary(&[Keys::Text("{x}".into())]).len(), 6);
    }
}
