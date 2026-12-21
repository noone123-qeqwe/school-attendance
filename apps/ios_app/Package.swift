// swift-tools-version: 5.9
import PackageDescription

let package = Package(
    name: "SmartAttendanceBiometrics",
    platforms: [
        .iOS(.v15),
        .macOS(.v13),
    ],
    products: [
        .library(
            name: "SmartAttendanceBiometrics",
            targets: ["SmartAttendanceBiometrics"]
        ),
    ],
    targets: [
        .target(
            name: "SmartAttendanceBiometrics",
            path: "Sources/SmartAttendanceBiometrics"
        ),
        .testTarget(
            name: "SmartAttendanceBiometricsTests",
            dependencies: ["SmartAttendanceBiometrics"],
            path: "Tests/SmartAttendanceBiometricsTests"
        ),
    ]
)
