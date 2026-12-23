// The Billing app for Mac: a window showing the billing pages, which come from
// the bundled Python program (app/desktop.py --serve) on this Mac only.
import Cocoa
import WebKit

let environment = ProcessInfo.processInfo.environment
// Used by test.sh only: JavaScript to run on every page, and a folder for PDFs.
let testScript = environment["BILLING_TEST_SCRIPT"].flatMap { try? String(contentsOfFile: $0, encoding: .utf8) }
let testFolder = environment["BILLING_TEST_FOLDER"].map { URL(fileURLWithPath: $0) }

/// Runs the server. It stops by itself when this app ends, even after a crash,
/// because its input is then closed.
final class Server {
    private let process = Process()
    private let input = Pipe()

    func start(_ done: @escaping (Int?) -> Void) {
        let resources = Bundle.main.resourceURL!
        #if arch(arm64)
        let python = resources.appendingPathComponent("python-arm64/bin/python3")
        #else
        let python = resources.appendingPathComponent("python-x86_64/bin/python3")
        #endif
        let output = Pipe()
        process.executableURL = python
        process.arguments = ["-s", "desktop.py", "--serve"]
        process.currentDirectoryURL = resources.appendingPathComponent("app")
        process.environment = environment.merging([
            "PYTHONPATH": resources.appendingPathComponent("packages").path,
            "PYTHONDONTWRITEBYTECODE": "1",  // changing the app would break its signature
            "PYTHONUTF8": "1",
        ]) { $1 }
        process.standardInput = input
        process.standardOutput = output
        do { try process.run() } catch { return done(nil) }
        DispatchQueue.global().async {
            let line = String(data: output.fileHandleForReading.availableData, encoding: .utf8) ?? ""
            let port = Int(line.trimmingCharacters(in: .whitespacesAndNewlines))
            DispatchQueue.main.async { done(port) }
        }
    }

    func stop() {
        guard process.isRunning else { return }
        try? input.fileHandleForWriting.close()
        let limit = Date().addingTimeInterval(5)
        while process.isRunning && Date() < limit { usleep(50_000) }
        if process.isRunning { process.terminate() }
    }
}

final class App: NSObject, NSApplicationDelegate, NSWindowDelegate, WKNavigationDelegate,
                 WKUIDelegate, WKDownloadDelegate, WKScriptMessageHandler {
    private let server = Server()
    private var home: URL?
    private var windows: [NSWindow] = []
    private var saved: [ObjectIdentifier: URL] = [:]

    // Starting and stopping

    func applicationDidFinishLaunching(_ notification: Notification) {
        NSApp.mainMenu = makeMenu()
        NSApp.activate(ignoringOtherApps: true)
        server.start { port in
            guard let port = port else {
                self.tell("Billing could not start",
                          "Details are in the file billing.log, in the BillingData folder in your home folder.")
                return NSApp.terminate(nil)
            }
            self.home = URL(string: "http://127.0.0.1:\(port)/")
            self.openHome()
        }
    }

    func applicationShouldTerminateAfterLastWindowClosed(_ app: NSApplication) -> Bool { true }
    func applicationSupportsSecureRestorableState(_ app: NSApplication) -> Bool { true }
    func applicationWillTerminate(_ notification: Notification) { server.stop() }

    @objc func openHome() {
        guard let home = home else { return }
        let settings = WKWebViewConfiguration()
        // window.print() does nothing in a web view, so pass it on to the app.
        settings.userContentController.addUserScript(WKUserScript(
            source: "window.print = () => webkit.messageHandlers.print.postMessage('');",
            injectionTime: .atDocumentStart, forMainFrameOnly: true))
        settings.userContentController.add(self, name: "print")
        show(settings, name: "main").load(URLRequest(url: home))
    }

    private func show(_ settings: WKWebViewConfiguration, name: String) -> WKWebView {
        let view = WKWebView(frame: NSRect(x: 0, y: 0, width: 1200, height: 800), configuration: settings)
        view.navigationDelegate = self
        view.uiDelegate = self
        view.allowsBackForwardNavigationGestures = true
        let window = NSWindow(contentRect: view.frame, styleMask: [.titled, .closable, .miniaturizable, .resizable],
                              backing: .buffered, defer: false)
        window.isReleasedWhenClosed = false
        window.contentView = view
        window.title = "Billing"
        window.minSize = NSSize(width: 480, height: 400)
        window.delegate = self
        window.center()
        if name == "main" && windows.isEmpty { window.setFrameAutosaveName(name) }
        windows.append(window)
        window.makeKeyAndOrderFront(nil)
        return view
    }

    func windowWillClose(_ notification: Notification) {
        windows.removeAll { $0 === notification.object as? NSWindow }
    }

    // Pages

    private func isOurs(_ url: URL?) -> Bool {
        guard let url = url else { return true }
        return url.scheme == "about" || (url.host == home?.host && url.port == home?.port)
    }

    private func openOutside(_ url: URL?) {
        guard let url = url, ["http", "https", "mailto", "tel", "upi"].contains(url.scheme ?? "") else { return }
        NSWorkspace.shared.open(url)
    }

    func webView(_ view: WKWebView, decidePolicyFor action: WKNavigationAction,
                 decisionHandler: @escaping (WKNavigationActionPolicy) -> Void) {
        if action.shouldPerformDownload { return decisionHandler(.download) }
        if isOurs(action.request.url) { return decisionHandler(.allow) }
        openOutside(action.request.url)
        decisionHandler(.cancel)
    }

    func webView(_ view: WKWebView, decidePolicyFor response: WKNavigationResponse,
                 decisionHandler: @escaping (WKNavigationResponsePolicy) -> Void) {
        let header = (response.response as? HTTPURLResponse)?.value(forHTTPHeaderField: "Content-Disposition") ?? ""
        decisionHandler(header.hasPrefix("attachment") || !response.canShowMIMEType ? .download : .allow)
    }

    // Links that open a new tab in a browser, such as printing a bill.
    func webView(_ view: WKWebView, createWebViewWith settings: WKWebViewConfiguration,
                 for action: WKNavigationAction, windowFeatures: WKWindowFeatures) -> WKWebView? {
        if isOurs(action.request.url) { return show(settings, name: "extra") }
        openOutside(action.request.url)
        return nil
    }

    func webView(_ view: WKWebView, didFinish navigation: WKNavigation!) {
        view.window?.title = view.title.flatMap { $0.isEmpty ? nil : $0 } ?? "Billing"
        if let testScript = testScript { view.evaluateJavaScript(testScript) }
    }

    func webView(_ view: WKWebView, didFailProvisionalNavigation navigation: WKNavigation!, withError error: Error) {
        let code = (error as NSError).code
        // Not failures: a page replaced by another one, or turned into a download.
        if code == NSURLErrorCancelled || code == 102 { return }
        tell("This page could not be opened", error.localizedDescription, on: view.window)
    }

    func webViewWebContentProcessDidTerminate(_ view: WKWebView) { view.reload() }

    // Messages and choosing files

    private func tell(_ title: String, _ text: String, on window: NSWindow? = nil) {
        let alert = NSAlert()
        alert.messageText = title
        alert.informativeText = text
        if let window = window { alert.beginSheetModal(for: window) } else { alert.runModal() }
    }

    func webView(_ view: WKWebView, runJavaScriptAlertPanelWithMessage message: String,
                 initiatedByFrame frame: WKFrameInfo, completionHandler: @escaping () -> Void) {
        let alert = NSAlert()
        alert.messageText = message
        alert.runModal()
        completionHandler()
    }

    func webView(_ view: WKWebView, runJavaScriptConfirmPanelWithMessage message: String,
                 initiatedByFrame frame: WKFrameInfo, completionHandler: @escaping (Bool) -> Void) {
        if testScript != nil {
            print("page asked: \(message)")
            fflush(stdout)
            return completionHandler(true)
        }
        let alert = NSAlert()
        alert.messageText = message
        alert.addButton(withTitle: "OK")
        alert.addButton(withTitle: "Cancel")
        completionHandler(alert.runModal() == .alertFirstButtonReturn)
    }

    func webView(_ view: WKWebView, runOpenPanelWith parameters: WKOpenPanelParameters,
                 initiatedByFrame frame: WKFrameInfo, completionHandler: @escaping ([URL]?) -> Void) {
        let panel = NSOpenPanel()
        panel.allowsMultipleSelection = parameters.allowsMultipleSelection
        panel.begin { completionHandler($0 == .OK ? panel.urls : nil) }
    }

    // Downloads go to the Downloads folder, and are then shown in Finder.

    func webView(_ view: WKWebView, navigationAction: WKNavigationAction, didBecome download: WKDownload) {
        download.delegate = self
    }

    func webView(_ view: WKWebView, navigationResponse: WKNavigationResponse, didBecome download: WKDownload) {
        download.delegate = self
    }

    func download(_ download: WKDownload, decideDestinationUsing response: URLResponse, suggestedFilename: String,
                  completionHandler: @escaping (URL?) -> Void) {
        let folder = testFolder ?? FileManager.default.urls(for: .downloadsDirectory, in: .userDomainMask)[0]
        let name = (suggestedFilename as NSString).lastPathComponent as NSString
        var file = folder.appendingPathComponent(name as String)
        var number = 2
        while FileManager.default.fileExists(atPath: file.path) {
            file = folder.appendingPathComponent("\(name.deletingPathExtension) \(number).\(name.pathExtension)")
            number += 1
        }
        saved[ObjectIdentifier(download)] = file
        completionHandler(file)
    }

    func downloadDidFinish(_ download: WKDownload) {
        guard let file = saved.removeValue(forKey: ObjectIdentifier(download)), testFolder == nil else { return }
        NSWorkspace.shared.activateFileViewerSelecting([file])
    }

    func download(_ download: WKDownload, didFailWithError error: Error, resumeData: Data?) {
        saved.removeValue(forKey: ObjectIdentifier(download))
        tell("The file could not be saved", error.localizedDescription)
    }

    // Printing

    func userContentController(_ controller: WKUserContentController, didReceive message: WKScriptMessage) {
        if let view = message.webView { printPage(view) }
    }

    @objc func printCurrentPage() {
        if let view = NSApp.keyWindow?.contentView as? WKWebView { printPage(view) }
    }

    private func printPage(_ view: WKWebView) {
        guard let window = view.window else { return }
        // Web views ignore the paper size and margins set by the page.
        let mm = 72.0 / 25.4
        let receipt = view.url?.path.contains("/thermal") ?? false
        let info = NSPrintInfo.shared.copy() as! NSPrintInfo
        info.paperSize = receipt ? NSSize(width: 80 * mm, height: 297 * mm) : NSSize(width: 210 * mm, height: 297 * mm)
        let margin = (receipt ? 3 : 12) * mm
        info.leftMargin = margin
        info.rightMargin = margin
        info.topMargin = margin
        info.bottomMargin = margin
        info.horizontalPagination = .fit
        info.verticalPagination = .automatic
        info.isHorizontallyCentered = false
        info.isVerticallyCentered = false
        if let folder = testFolder {
            info.jobDisposition = .save
            info.dictionary()[NSPrintInfo.AttributeKey.jobSavingURL] =
                folder.appendingPathComponent(receipt ? "receipt.pdf" : "a4.pdf")
        }
        let job = view.printOperation(with: info)
        job.jobTitle = view.title ?? "Billing"
        job.showsPrintPanel = testFolder == nil
        job.showsProgressPanel = testFolder == nil
        job.printPanel.options.formUnion([.showsPaperSize, .showsOrientation, .showsScaling])
        job.view?.frame = view.bounds  // without a size the pages come out blank
        job.runModal(for: window, delegate: nil, didRun: nil, contextInfo: nil)
    }

    // Menus, which also make the usual shortcuts such as Cmd+C work.

    private func makeMenu() -> NSMenu {
        func menu(_ title: String, _ items: [NSMenuItem]) -> NSMenuItem {
            let holder = NSMenuItem()
            holder.submenu = NSMenu(title: title)
            items.forEach { holder.submenu!.addItem($0) }
            return holder
        }
        func item(_ title: String, _ action: Selector, _ key: String) -> NSMenuItem {
            NSMenuItem(title: title, action: action, keyEquivalent: key)
        }
        let bar = NSMenu()
        bar.addItem(menu("Billing", [
            item("About Billing", #selector(NSApplication.orderFrontStandardAboutPanel(_:)), ""),
            .separator(),
            item("Hide Billing", #selector(NSApplication.hide(_:)), "h"),
            item("Quit Billing", #selector(NSApplication.terminate(_:)), "q")]))
        bar.addItem(menu("File", [
            item("New Window", #selector(openHome), "n"),
            item("Close Window", #selector(NSWindow.performClose(_:)), "w"),
            .separator(),
            item("Print…", #selector(printCurrentPage), "p")]))
        bar.addItem(menu("Edit", [
            item("Undo", Selector(("undo:")), "z"),
            item("Redo", Selector(("redo:")), "Z"),
            .separator(),
            item("Cut", #selector(NSText.cut(_:)), "x"),
            item("Copy", #selector(NSText.copy(_:)), "c"),
            item("Paste", #selector(NSText.paste(_:)), "v"),
            item("Select All", #selector(NSText.selectAll(_:)), "a")]))
        bar.addItem(menu("View", [
            item("Back", #selector(WKWebView.goBack(_:)), "["),
            item("Forward", #selector(WKWebView.goForward(_:)), "]"),
            item("Reload", #selector(WKWebView.reload(_:)), "r")]))
        return bar
    }
}

let delegate = App()
NSApplication.shared.delegate = delegate
NSApplication.shared.setActivationPolicy(.regular)
NSApplication.shared.run()
