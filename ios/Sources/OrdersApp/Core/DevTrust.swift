import Foundation

func makeAppSession() -> URLSession {
    #if DEBUG
    return URLSession(configuration: .default, delegate: DevTrustDelegate(devHost: AppConfig.devHost), delegateQueue: nil)
    #else
    return URLSession(configuration: .default)
    #endif
}

#if DEBUG
/// Trusts the local DDEV dev certificate for the configured dev host ONLY.
/// Compiled out of release builds, where default system validation applies.
final class DevTrustDelegate: NSObject, URLSessionDelegate, @unchecked Sendable {
    private let devHost: String
    init(devHost: String) { self.devHost = devHost }

    func urlSession(_ session: URLSession,
                    didReceive challenge: URLAuthenticationChallenge,
                    completionHandler: @escaping (URLSession.AuthChallengeDisposition, URLCredential?) -> Void) {
        guard challenge.protectionSpace.authenticationMethod == NSURLAuthenticationMethodServerTrust,
              challenge.protectionSpace.host == devHost,
              let trust = challenge.protectionSpace.serverTrust else {
            completionHandler(.performDefaultHandling, nil)
            return
        }
        completionHandler(.useCredential, URLCredential(trust: trust))
    }
}
#endif
