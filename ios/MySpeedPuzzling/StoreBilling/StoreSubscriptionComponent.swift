import HotwireNative
import UIKit

/// Bridge component `store-subscription` (docs/features/mobile-apps/store-billing-bridge.md): the paywall page asks for
/// prices (`connect`), a purchase, a restore or Apple's subscription sheet (`manage`); this runs it with StoreKit 2 and
/// replies. Registered only in builds with store billing on (`MSP_STORE_BILLING`, see `BridgeComponents`).
final class StoreSubscriptionComponent: BridgeComponent {
    override class var name: String { "store-subscription" } // = StoreSubscriptionContract.componentName (NativeContractTest)

    private typealias C = StoreSubscriptionContract

    private var billing: StoreKitBilling { .shared }

    private var windowScene: UIWindowScene? {
        (delegate?.destination as? UIViewController)?.view.window?.windowScene
    }

    override func onReceive(message: Message) {
        switch message.event {
        case "connect":
            let data: C.ConnectData? = message.data()
            Task {
                let reply = await billing.connect(requested: data?.requested ?? C.standardProducts)
                _ = try? await self.reply(to: "connect", with: reply)
            }
        case "purchase":
            // One at a time: the running purchase answers (the last purchase message)
            guard !billing.isPurchaseRunning else { return }
            let request = C.purchaseRequest(message.data())
            let scene = windowScene
            Task {
                guard let outcome = await billing.purchase(request, confirmIn: scene) else { return }
                _ = try? await self.reply(to: "purchase", with: C.reply(outcome))
            }
        case "restore":
            Task {
                let outcome = await billing.restore()
                _ = try? await self.reply(to: "restore", with: C.reply(outcome))
            }
        case "manage":
            let scene = windowScene
            Task {
                await billing.manage(in: scene)
                _ = try? await self.reply(to: "manage", with: C.manageClosed)
            }
        default:
            break
        }
    }
}
