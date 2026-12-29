import Foundation

/// How MySpeedPuzzling writes a number, the website's rule (`src/Value/PlainNumber.php`): never a comma between the thousands. Up to
/// 99999 the digits stand alone ("18380"), from 100000 on a no-break space sets the thousands apart ("610 000"). Android's twin:
/// `PlainNumber.kt`
enum PlainNumber {
    static func text(_ value: Int) -> String {
        let digits = String(value.magnitude)
        guard digits.count > 5 else { return String(value) }
        var text = ""
        for (index, digit) in digits.enumerated() {
            if index > 0, (digits.count - index).isMultiple(of: 3) { text.append("\u{00A0}") }
            text.append(digit)
        }
        return value < 0 ? "-" + text : text
    }
}
