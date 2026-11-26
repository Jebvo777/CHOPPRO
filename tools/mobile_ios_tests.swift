import XCTest

final class MobileChecks: XCTestCase {
    func testExplicitPortalBeforeLogin() throws {
        continueAfterFailure = false
        let app = XCUIApplication(bundleIdentifier: "ru.choppro.guard")
        let loopbackPortal = "https://127.0.0.1:9/"
        app.launch()

        XCTAssertTrue(app.staticTexts["Подключить портал"].waitForExistence(timeout: 90))
        let address = app.textFields["server-url"]
        XCTAssertTrue(address.waitForExistence(timeout: 20))
        let initialValue = address.value as? String ?? ""
        XCTAssertTrue(initialValue.isEmpty || initialValue == address.placeholderValue)
        XCTAssertFalse(app.buttons["portal-confirm"].isEnabled)

        let insecure = "http://127.0.0.1:9/"
        address.tap()
        address.typeText(insecure + "\n")
        app.buttons["portal-confirm"].tap()
        XCTAssertTrue(app.staticTexts["Укажите адрес с HTTPS"].waitForExistence(timeout: 10))

        address.tap()
        address.typeText(String(repeating: XCUIKeyboardKey.delete.rawValue, count: insecure.count))
        address.typeText(loopbackPortal + "\n")
        app.buttons["portal-confirm"].tap()
        XCTAssertTrue(app.staticTexts["Вход сотрудника"].waitForExistence(timeout: 20))
        let portal = app.descendants(matching: .any)["current-portal"]
        XCTAssertTrue(portal.waitForExistence(timeout: 10))
        XCTAssertTrue(portal.label.contains(loopbackPortal))
        XCTAssertFalse(app.buttons["login-submit"].isEnabled)

        let login = XCTAttachment(screenshot: app.screenshot())
        login.name = "Вход на выбранный портал"
        login.lifetime = .keepAlways
        add(login)

        app.terminate()
        app.launch()
        XCTAssertTrue(app.staticTexts["Вход сотрудника"].waitForExistence(timeout: 30))
        XCTAssertTrue(portal.label.contains(loopbackPortal))
        app.buttons["change-portal"].tap()
        XCTAssertTrue(app.staticTexts["Подключить портал"].waitForExistence(timeout: 15))
    }
}
