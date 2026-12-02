import Foundation

enum Environment {
    /// The site the app shows; set per build configuration in ios/Config/*.xcconfig.
    static let baseURL: URL = {
        guard let value = Bundle.main.object(forInfoDictionaryKey: "MSPBaseURL") as? String,
              let url = URL(string: value) else {
            fatalError("MSPBaseURL missing in Info.plist")
        }
        return url
    }()
}
