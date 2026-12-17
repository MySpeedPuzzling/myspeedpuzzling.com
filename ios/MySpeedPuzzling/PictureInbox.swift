import Foundation
import ImageIO
import UniformTypeIdentifiers

/// Pictures the page hands over part by part (PictureShareComponent, docs/features/mobile-apps/share-studio.md "What the
/// shell accepts"; Android PictureInbox.kt): only JPEG and PNG, by their bytes whatever the page says, in order, within the
/// limits - else the whole batch goes. Files lie in a folder of our own in the caches, with names of our own: nothing the
/// page sends ever becomes a path.
actor PictureInbox {
    struct Part: Decodable {
        var batch: String
        var index: Int
        var count: Int
        var type: String
        var part: Int
        var parts: Int
        var data: String
    }

    static let maxPictures = 10
    static let maxPicture = 8 * 1024 * 1024
    static let maxAll = 40 * 1024 * 1024
    static let maxPart = 2 * 1024 * 1024
    static let maxSide = 8000
    private static let keptFor: TimeInterval = 60 * 60
    private static let types: [String: UTType] = ["image/jpeg": .jpeg, "image/png": .png]

    static var defaultRoot: URL {
        FileManager.default.urls(for: .cachesDirectory, in: .userDomainMask)[0].appendingPathComponent("shared-pictures", isDirectory: true)
    }

    private let root: URL
    private let now: @Sendable () -> Date
    private var batch: String?
    private var folder: URL?
    private var count = 0
    private var expectedPart = 0
    private var bytesOfOne = 0
    private var bytesOfAll = 0
    private var done: [URL] = []

    init(root: URL = PictureInbox.defaultRoot, now: @escaping @Sendable () -> Date = { Date() }) {
        self.root = root
        self.now = now
    }

    func receive(_ part: Part) -> Bool {
        if part.batch != batch {
            start(part)
        }
        guard fits(part), (try? keep(part)) == true else {
            drop()
            return false
        }

        return true
    }

    /// The batch's pictures in their order - nil unless every one of them is here
    func pictures(_ batch: String) -> [URL]? {
        guard batch == self.batch, !done.isEmpty, done.count == count,
              done.allSatisfy({ FileManager.default.fileExists(atPath: $0.path) }) else { return nil }

        return done
    }

    private func start(_ first: Part) {
        Self.removeOld(in: root, now: now())
        batch = first.batch
        count = first.count
        folder = root.appendingPathComponent(UUID().uuidString, isDirectory: true)
        expectedPart = 0
        bytesOfOne = 0
        bytesOfAll = 0
        done = []
    }

    private func fits(_ part: Part) -> Bool {
        (1...64).contains(part.batch.count) && (1...Self.maxPictures).contains(part.count) && part.count == count
            && Self.types[part.type] != nil && part.index == done.count && part.index < count
            && part.part == expectedPart && part.part < part.parts && part.data.utf8.count <= Self.maxPart
    }

    private func keep(_ part: Part) throws -> Bool {
        guard let folder, let type = Self.types[part.type], let bytes = Data(base64Encoded: part.data), !bytes.isEmpty else { return false }
        let file = folder.appendingPathComponent("MySpeedPuzzling-\(part.index + 1).\(type == .png ? "png" : "jpg")")
        bytesOfOne += bytes.count
        bytesOfAll += bytes.count
        guard bytesOfOne <= Self.maxPicture, bytesOfAll <= Self.maxAll else { return false }

        if part.part == 0 {
            try FileManager.default.createDirectory(at: folder, withIntermediateDirectories: true)
            try bytes.write(to: file)
        } else {
            let handle = try FileHandle(forWritingTo: file)
            defer { try? handle.close() }
            try handle.seekToEnd()
            try handle.write(contentsOf: bytes)
        }

        guard part.part == part.parts - 1 else {
            expectedPart += 1
            return true
        }
        guard Self.isPicture(file, of: type) else { return false }
        done.append(file)
        expectedPart = 0
        bytesOfOne = 0

        return true
    }

    private func drop() {
        if let folder {
            try? FileManager.default.removeItem(at: folder)
        }
        folder = nil
        batch = nil
        count = 0
        done = []
    }

    /// Never right after a share: the app that took the picture may still be reading it
    static func removeOld(in root: URL = defaultRoot, now: Date = Date()) {
        let folders = (try? FileManager.default.contentsOfDirectory(at: root, includingPropertiesForKeys: [.contentModificationDateKey])) ?? []
        for folder in folders {
            guard let changed = try? folder.resourceValues(forKeys: [.contentModificationDateKey]).contentModificationDate,
                  now.timeIntervalSince(changed) > keptFor else { continue }
            try? FileManager.default.removeItem(at: folder)
        }
    }

    /// Really a picture of that type (ImageIO looks at the bytes, never at the name), of a size a phone can show
    static func isPicture(_ file: URL, of type: UTType) -> Bool {
        guard let source = CGImageSourceCreateWithURL(file as CFURL, nil),
              CGImageSourceGetType(source) as String? == type.identifier,
              CGImageSourceGetStatus(source) == .statusComplete,
              let properties = CGImageSourceCopyPropertiesAtIndex(source, 0, nil) as? [CFString: Any],
              let width = properties[kCGImagePropertyPixelWidth] as? Int,
              let height = properties[kCGImagePropertyPixelHeight] as? Int else { return false }

        return (1...maxSide).contains(width) && (1...maxSide).contains(height)
    }
}
