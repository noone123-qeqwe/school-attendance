package com.school.attendance.biometrics.enrollment;

import java.lang.reflect.Field;
import java.util.ArrayDeque;
import java.util.ArrayList;
import java.util.Arrays;
import java.util.Collections;
import java.util.HashSet;
import java.util.List;
import java.util.Queue;
import java.util.Set;
import java.util.concurrent.atomic.AtomicInteger;

/**
 * Self-contained verification harness for the adaptive fingerprint enrollment architecture.
 * Uses only test doubles implementing {@link TrustedBiometricSubsystem} to exercise state-machine
 * logic, error handling, and security invariants; production code never fabricates readings.
 */
public final class AdaptiveFingerprintEnrollmentEngineTest {

    public static void main(String[] args) {
        int passed = 0;
        Runnable[] tests = new Runnable[] {
                AdaptiveFingerprintEnrollmentEngineTest::testDefaultWorkflowsAreDistinctAndSequential,
                AdaptiveFingerprintEnrollmentEngineTest::testCapacitiveWorkflowHandlesQualityRetriesAndVariableScanCount,
                AdaptiveFingerprintEnrollmentEngineTest::testOpticalInDisplayWorkflowExecutesIlluminationStages,
                AdaptiveFingerprintEnrollmentEngineTest::testUltrasonicWorkflowExecutesTenStagesAndAcousticReconstruction,
                AdaptiveFingerprintEnrollmentEngineTest::testOpticalSurfaceWorkflowUsesPrismIllumination,
                AdaptiveFingerprintEnrollmentEngineTest::testGenericWorkflowRequiresDeclaredNativeMethod,
                AdaptiveFingerprintEnrollmentEngineTest::testSandboxedPlatformDelegatesWithoutSimulating,
                AdaptiveFingerprintEnrollmentEngineTest::testEnginePrefersEnrollmentCapableAdapterOverSandboxedPlatform,
                AdaptiveFingerprintEnrollmentEngineTest::testErrorHandlingAndSingleAbortOnInterruption,
                AdaptiveFingerprintEnrollmentEngineTest::testRejectsUnconfirmedTemplateStorage,
                AdaptiveFingerprintEnrollmentEngineTest::testNoRawBiometricByteArraysInPublicContracts,
                AdaptiveFingerprintEnrollmentEngineTest::testVerificationAdapters,
                AdaptiveFingerprintEnrollmentEngineTest::testVerificationUsesEnrolledReader,
                AdaptiveFingerprintEnrollmentEngineTest::testBlockedVerification,
                AdaptiveFingerprintEnrollmentEngineTest::testForeignSampleRejected,
                AdaptiveFingerprintEnrollmentEngineTest::testCapabilityProfileJsonEscaping
        };

        for (Runnable test : tests) {
            test.run();
            passed++;
        }
        System.out.println("PASS: " + passed + " adaptive fingerprint enrollment tests succeeded.");
    }

    private static void testDefaultWorkflowsAreDistinctAndSequential() {
        AdaptiveFingerprintEnrollmentEngine engine =
                new AdaptiveFingerprintEnrollmentEngine(stubSandboxedSubsystem(true, null));

        assertEquals(9, engine.getWorkflow(FingerprintSensorTechnology.CAPACITIVE).getStages().size(), "capacitive stages");
        assertEquals(9, engine.getWorkflow(FingerprintSensorTechnology.OPTICAL_IN_DISPLAY).getStages().size(), "optical in-display stages");
        assertEquals(10, engine.getWorkflow(FingerprintSensorTechnology.ULTRASONIC_IN_DISPLAY).getStages().size(), "ultrasonic stages");
        assertEquals(9, engine.getWorkflow(FingerprintSensorTechnology.OPTICAL_SURFACE).getStages().size(), "optical surface stages");
        assertEquals(8, engine.getWorkflow(FingerprintSensorTechnology.OTHER).getStages().size(), "other sensor stages");

        Set<String> allCodes = new HashSet<>();
        Set<String> mechanisms = new HashSet<>();
        for (FingerprintEnrollmentWorkflow wf : engine.getRegisteredWorkflows().values()) {
            List<EnrollmentStageSpec> stages = wf.getStages();
            for (int i = 0; i < stages.size(); i++) {
                assertEquals(i + 1, stages.get(i).getOrder(), wf.getTechnology() + " order");
                assertTrue(allCodes.add(stages.get(i).getCode()), "duplicate stage code: " + stages.get(i).getCode());
                assertTrue(stages.get(i).getBoundary() != ExecutionBoundary.APP_EXPOSED,
                        "low-level stage should not claim APP_EXPOSED: " + stages.get(i).getCode());
            }
            assertTrue(mechanisms.add(wf.getAcquisitionMechanismSummary()), "distinct mechanism summary");
        }
        assertEquals(5, mechanisms.size(), "five distinct mechanisms");
    }

    private static void testCapacitiveWorkflowHandlesQualityRetriesAndVariableScanCount() {
        // Run with 2 accepted samples (after 1 no-finger + 1 moisture retry)
        EnrollmentResult runTwo = runScriptedEnrollment(
                FingerprintSensorTechnology.CAPACITIVE,
                null,
                Arrays.asList(
                        TrustedBiometricSubsystem.AcquisitionOutcome.noFingerDetected("No contact"),
                        TrustedBiometricSubsystem.AcquisitionOutcome.sample(sample(1, FingerprintSensorTechnology.CAPACITIVE, EnrollmentQualityCode.MOISTURE_OR_INTERFERENCE, null, 2)),
                        TrustedBiometricSubsystem.AcquisitionOutcome.sample(sample(2, FingerprintSensorTechnology.CAPACITIVE, EnrollmentQualityCode.GOOD, 55, 1)),
                        TrustedBiometricSubsystem.AcquisitionOutcome.sample(sample(3, FingerprintSensorTechnology.CAPACITIVE, EnrollmentQualityCode.GOOD, 100, 0))
                ),
                Arrays.asList(
                        new TrustedBiometricSubsystem.CoverageAssessment(false, 55, 1, Collections.singletonList("upper_edge")),
                        new TrustedBiometricSubsystem.CoverageAssessment(true, 100, 0, Collections.<String>emptyList())
                ),
                true);

        assertEquals(EnrollmentResult.Status.SUCCESS, runTwo.getStatus(), "capacitive runTwo success");
        assertEquals(2, runTwo.getSamplesAccepted(), "runTwo accepted");
        assertEquals(1, runTwo.getSamplesRejectedForQuality(), "runTwo rejected");
        assertTrue(runTwo.getExecutedStageCodes().contains("CAP_MEASUREMENT"), "contains CAP_MEASUREMENT");
        assertTrue(runTwo.getExecutedStageCodes().contains("CAP_SECURE_ENROLLMENT"), "contains CAP_SECURE_ENROLLMENT");

        // Run with 5 accepted samples to verify there is no hardcoded scan count
        List<TrustedBiometricSubsystem.AcquisitionOutcome> fiveOutcomes = new ArrayList<>();
        List<TrustedBiometricSubsystem.CoverageAssessment> fiveCoverages = new ArrayList<>();
        for (int i = 1; i <= 5; i++) {
            fiveOutcomes.add(TrustedBiometricSubsystem.AcquisitionOutcome.sample(
                    sample(i, FingerprintSensorTechnology.CAPACITIVE, EnrollmentQualityCode.GOOD, i * 20, 5 - i)));
            fiveCoverages.add(new TrustedBiometricSubsystem.CoverageAssessment(i == 5, i * 20, 5 - i,
                    i == 5 ? Collections.<String>emptyList() : Collections.singletonList("region_" + i)));
        }
        EnrollmentResult runFive = runScriptedEnrollment(FingerprintSensorTechnology.CAPACITIVE, null, fiveOutcomes, fiveCoverages, true);
        assertEquals(EnrollmentResult.Status.SUCCESS, runFive.getStatus(), "capacitive runFive success");
        assertEquals(5, runFive.getSamplesAccepted(), "runFive accepted");
    }

    private static void testOpticalInDisplayWorkflowExecutesIlluminationStages() {
        List<String> remediationMessages = new ArrayList<>();
        ScriptedSubsystem sub = new ScriptedSubsystem(
                profileFor(FingerprintSensorTechnology.OPTICAL_IN_DISPLAY, "OLED optical imaging", true),
                Arrays.asList(
                        TrustedBiometricSubsystem.AcquisitionOutcome.sample(sample(1, FingerprintSensorTechnology.OPTICAL_IN_DISPLAY, EnrollmentQualityCode.ILLUMINATION_INCONSISTENT, null, null)),
                        TrustedBiometricSubsystem.AcquisitionOutcome.completedByHardware(sample(2, FingerprintSensorTechnology.OPTICAL_IN_DISPLAY, EnrollmentQualityCode.GOOD, 100, 0))
                ),
                Collections.<TrustedBiometricSubsystem.CoverageAssessment>emptyList(),
                true);

        AdaptiveFingerprintEnrollmentEngine engine = new AdaptiveFingerprintEnrollmentEngine(sub);
        EnrollmentResult result = engine.enroll(new EnrollmentCancellationSignal(), new EnrollmentProgressListener() {
            @Override
            public void onAdditionalSampleRequested(EnrollmentErrorCode reasonCode, EnrollmentQualityCode qualityCode,
                                                    String remediationMessage, List<String> missingRegions, Integer remainingSamplesHint) {
                remediationMessages.add(remediationMessage);
            }
        });

        assertEquals(EnrollmentResult.Status.SUCCESS, result.getStatus(), "optical in-display success");
        assertEquals(1, result.getSamplesAccepted(), "optical accepted");
        assertEquals(1, result.getSamplesRejectedForQuality(), "optical rejected");
        assertTrue(result.getExecutedStageCodes().contains("OPT_UD_ILLUMINATION"), "contains OPT_UD_ILLUMINATION");
        assertTrue(remediationMessages.get(0).toLowerCase().contains("illumination"), "optical-specific guidance");
    }

    private static void testUltrasonicWorkflowExecutesTenStagesAndAcousticReconstruction() {
        List<String> remediationMessages = new ArrayList<>();
        ScriptedSubsystem sub = new ScriptedSubsystem(
                profileFor(FingerprintSensorTechnology.ULTRASONIC_IN_DISPLAY, "PMUT pulse-echo", true),
                Arrays.asList(
                        TrustedBiometricSubsystem.AcquisitionOutcome.sample(sample(1, FingerprintSensorTechnology.ULTRASONIC_IN_DISPLAY, EnrollmentQualityCode.ACOUSTIC_COUPLING_WEAK, null, null)),
                        TrustedBiometricSubsystem.AcquisitionOutcome.completedByHardware(sample(2, FingerprintSensorTechnology.ULTRASONIC_IN_DISPLAY, EnrollmentQualityCode.GOOD, 100, 0))
                ),
                Collections.<TrustedBiometricSubsystem.CoverageAssessment>emptyList(),
                true);

        EnrollmentResult result = new AdaptiveFingerprintEnrollmentEngine(sub).enroll(
                new EnrollmentCancellationSignal(),
                new EnrollmentProgressListener() {
                    @Override
                    public void onAdditionalSampleRequested(EnrollmentErrorCode reasonCode, EnrollmentQualityCode qualityCode,
                                                            String remediationMessage, List<String> missingRegions, Integer remainingSamplesHint) {
                        remediationMessages.add(remediationMessage);
                    }
                });

        assertEquals(EnrollmentResult.Status.SUCCESS, result.getStatus(), "ultrasonic success");
        List<String> codes = result.getExecutedStageCodes();
        int tx = codes.indexOf("ULT_UD_SIGNAL_TRANSMISSION");
        int rx = codes.indexOf("ULT_UD_REFLECTION_ACQUISITION");
        int rec = codes.indexOf("ULT_UD_DATA_RECONSTRUCTION");
        int sig = codes.indexOf("ULT_UD_SIGNAL_PROCESSING");
        assertTrue(tx >= 0 && rx > tx && rec > rx && sig > rec, "ultrasonic stage order");
        assertTrue(remediationMessages.get(0).toLowerCase().contains("acoustic"), "ultrasonic-specific guidance");
    }

    private static void testOpticalSurfaceWorkflowUsesPrismIllumination() {
        EnrollmentResult result = runScriptedEnrollment(
                FingerprintSensorTechnology.OPTICAL_SURFACE,
                "FTIR prism platen",
                Collections.singletonList(TrustedBiometricSubsystem.AcquisitionOutcome.completedByHardware(
                        sample(1, FingerprintSensorTechnology.OPTICAL_SURFACE, EnrollmentQualityCode.GOOD, 100, 0))),
                Collections.<TrustedBiometricSubsystem.CoverageAssessment>emptyList(),
                true);

        assertEquals(EnrollmentResult.Status.SUCCESS, result.getStatus(), "optical surface success");
        assertTrue(result.getExecutedStageCodes().contains("OPT_SURF_PRISM_ILLUMINATION"), "prism illumination stage");
        assertTrue(!result.getExecutedStageCodes().contains("OPT_UD_ILLUMINATION"), "must not use display illumination");
    }

    private static void testGenericWorkflowRequiresDeclaredNativeMethod() {
        ScriptedSubsystem missingMethod = new ScriptedSubsystem(
                profileFor(FingerprintSensorTechnology.OTHER, "   ", true),
                Collections.<TrustedBiometricSubsystem.AcquisitionOutcome>emptyList(),
                Collections.<TrustedBiometricSubsystem.CoverageAssessment>emptyList(),
                true);
        EnrollmentResult unsupported = new AdaptiveFingerprintEnrollmentEngine(missingMethod)
                .enroll(new EnrollmentCancellationSignal(), null);
        assertEquals(EnrollmentResult.Status.UNSUPPORTED, unsupported.getStatus(), "blank native method unsupported");
        assertEquals(EnrollmentErrorCode.UNSUPPORTED_SENSOR_TECHNOLOGY, unsupported.getErrorCode(), "unsupported error code");

        EnrollmentResult thermal = runScriptedEnrollment(
                FingerprintSensorTechnology.OTHER,
                "Thermal pyroelectric line-sweep",
                Collections.singletonList(TrustedBiometricSubsystem.AcquisitionOutcome.completedByHardware(
                        sample(1, FingerprintSensorTechnology.OTHER, EnrollmentQualityCode.GOOD, 100, 0))),
                Collections.<TrustedBiometricSubsystem.CoverageAssessment>emptyList(),
                true);
        assertEquals(EnrollmentResult.Status.SUCCESS, thermal.getStatus(), "thermal generic workflow success");
        assertTrue(thermal.getExecutedStageCodes().contains("GEN_NATIVE_ACQUISITION"), "generic native acquisition");
    }

    private static void testSandboxedPlatformDelegatesWithoutSimulating() {
        AtomicInteger beginCalls = new AtomicInteger(0);
        TrustedBiometricSubsystem sandboxed = new TrustedBiometricSubsystem() {
            @Override public SensorCapabilityProfile probeCapabilities() {
                return SensorCapabilityProfile.builder(FingerprintSensorTechnology.UNKNOWN_OR_UNDISCLOSED)
                        .hardwarePresent(true)
                        .hasEnrolledBiometrics(true)
                        .biometricStrength(SensorCapabilityProfile.BiometricStrength.STRONG_CLASS_3)
                        .disclosedByPlatform(false)
                        .exposesMultiSampleEnrollment(false)
                        .build();
            }
            @Override public SessionHandle beginEnrollmentSession(FingerprintSensorTechnology t, EnrollmentCancellationSignal c) {
                beginCalls.incrementAndGet();
                throw new AssertionError("Must not begin session when exposesMultiSampleEnrollment is false");
            }
            @Override public AcquisitionOutcome acquireNextSample(SessionHandle s, EnrollmentCancellationSignal c) { throw new AssertionError(); }
            @Override public QualityAssessment evaluateSampleQuality(SessionHandle s, SensorAcquisitionSample sample) { throw new AssertionError(); }
            @Override public CoverageAssessment evaluateEnrollmentCoverage(SessionHandle s) { throw new AssertionError(); }
            @Override public EnrollmentConfirmation commitEnrollmentInTrustedEnvironment(SessionHandle s) { throw new AssertionError(); }
            @Override public void abortSession(SessionHandle s) {}
        };

        EnrollmentResult result = new AdaptiveFingerprintEnrollmentEngine(sandboxed)
                .enroll(new EnrollmentCancellationSignal(), null);
        assertEquals(EnrollmentResult.Status.DELEGATED_TO_OS_SUBSYSTEM, result.getStatus(), "delegated status");
        assertEquals(EnrollmentErrorCode.UNSUPPORTED_BY_APPLICATION_SANDBOX, result.getErrorCode(), "sandbox code");
        assertEquals(0, beginCalls.get(), "no session started");
        assertEquals(0, result.getSamplesAccepted(), "no fabricated samples");

        EnrollmentResult firstSetup = new AdaptiveFingerprintEnrollmentEngine(
                stubSandboxedSubsystem(true, EnrollmentErrorCode.BIOMETRICS_NOT_ENROLLED)).enroll(null, null);
        assertEquals(EnrollmentResult.Status.DELEGATED_TO_OS_SUBSYSTEM, firstSetup.getStatus(),
                "lack of enrollment should allow system setup");
    }

    private static void testEnginePrefersEnrollmentCapableAdapterOverSandboxedPlatform() {
        TrustedBiometricSubsystem sandboxed = stubSandboxedSubsystem(true, null);
        ScriptedSubsystem usbOptical = new ScriptedSubsystem(
                profileFor(FingerprintSensorTechnology.OPTICAL_SURFACE, "USB FTIR scanner", true),
                Collections.singletonList(TrustedBiometricSubsystem.AcquisitionOutcome.completedByHardware(
                        sample(1, FingerprintSensorTechnology.OPTICAL_SURFACE, EnrollmentQualityCode.GOOD, 100, 0))),
                Collections.<TrustedBiometricSubsystem.CoverageAssessment>emptyList(),
                true);

        AdaptiveFingerprintEnrollmentEngine engine =
                new AdaptiveFingerprintEnrollmentEngine(Arrays.asList(sandboxed, usbOptical));
        EnrollmentResult result = engine.enroll(new EnrollmentCancellationSignal(), null);
        assertEquals(EnrollmentResult.Status.SUCCESS, result.getStatus(), "prefers external capable adapter");
        assertEquals(FingerprintSensorTechnology.OPTICAL_SURFACE, result.getCapabilityProfile().getTechnology(), "selected optical surface");
    }

    private static void testErrorHandlingAndSingleAbortOnInterruption() {
        // No hardware
        EnrollmentResult noHw = new AdaptiveFingerprintEnrollmentEngine(stubSandboxedSubsystem(false, EnrollmentErrorCode.NO_HARDWARE))
                .enroll(new EnrollmentCancellationSignal(), null);
        assertEquals(EnrollmentResult.Status.FAILED, noHw.getStatus(), "no hardware failed");
        assertEquals(EnrollmentErrorCode.NO_HARDWARE, noHw.getErrorCode(), "NO_HARDWARE");

        // Security update required
        EnrollmentResult secUpdate = new AdaptiveFingerprintEnrollmentEngine(
                stubSandboxedSubsystem(true, EnrollmentErrorCode.SECURITY_UPDATE_REQUIRED))
                .enroll(new EnrollmentCancellationSignal(), null);
        assertEquals(EnrollmentErrorCode.SECURITY_UPDATE_REQUIRED, secUpdate.getErrorCode(), "SECURITY_UPDATE_REQUIRED");

        // Sensor init failure
        ScriptedSubsystem initFail = new ScriptedSubsystem(
                profileFor(FingerprintSensorTechnology.CAPACITIVE, "Capacitive array", true),
                Collections.<TrustedBiometricSubsystem.AcquisitionOutcome>emptyList(),
                Collections.<TrustedBiometricSubsystem.CoverageAssessment>emptyList(),
                true);
        initFail.failOnBegin = new BiometricSubsystemException(EnrollmentErrorCode.SENSOR_INITIALIZATION_FAILED, "init failed");
        EnrollmentResult initRes = new AdaptiveFingerprintEnrollmentEngine(initFail)
                .enroll(new EnrollmentCancellationSignal(), null);
        assertEquals(EnrollmentErrorCode.SENSOR_INITIALIZATION_FAILED, initRes.getErrorCode(), "SENSOR_INITIALIZATION_FAILED");

        // Cancellation mid-acquisition aborts exactly once
        EnrollmentCancellationSignal signal = new EnrollmentCancellationSignal();
        ScriptedSubsystem interruptSub = new ScriptedSubsystem(
                profileFor(FingerprintSensorTechnology.CAPACITIVE, "Capacitive array", true),
                Collections.singletonList(TrustedBiometricSubsystem.AcquisitionOutcome.noFingerDetected("waiting")),
                Collections.<TrustedBiometricSubsystem.CoverageAssessment>emptyList(),
                true);
        interruptSub.cancelOnAcquire = signal;
        EnrollmentResult interrupted = new AdaptiveFingerprintEnrollmentEngine(interruptSub).enroll(signal, null);
        assertEquals(EnrollmentResult.Status.INTERRUPTED, interrupted.getStatus(), "interrupted status");
        assertEquals(EnrollmentErrorCode.ENROLLMENT_INTERRUPTED, interrupted.getErrorCode(), "ENROLLMENT_INTERRUPTED");
        assertEquals(1, interruptSub.abortCount.get(), "abort called exactly once");
    }

    private static void testRejectsUnconfirmedTemplateStorage() {
        EnrollmentResult result = runScriptedEnrollment(
                FingerprintSensorTechnology.CAPACITIVE,
                null,
                Collections.singletonList(TrustedBiometricSubsystem.AcquisitionOutcome.completedByHardware(
                        sample(1, FingerprintSensorTechnology.CAPACITIVE, EnrollmentQualityCode.GOOD, 100, 0))),
                Collections.<TrustedBiometricSubsystem.CoverageAssessment>emptyList(),
                false);
        assertEquals(EnrollmentResult.Status.FAILED, result.getStatus(), "must fail without trusted storage confirmation");
        assertEquals(EnrollmentErrorCode.ENROLLMENT_FAILED, result.getErrorCode(), "ENROLLMENT_FAILED");
    }

    private static void testNoRawBiometricByteArraysInPublicContracts() {
        Class<?>[] contracts = new Class<?>[] {
                SensorAcquisitionSample.class,
                EnrollmentResult.class,
                TrustedBiometricSubsystem.EnrollmentConfirmation.class,
                SensorCapabilityProfile.class
        };
        for (Class<?> cls : contracts) {
            for (Field field : cls.getDeclaredFields()) {
                assertTrue(field.getType() != byte[].class, cls.getSimpleName() + "." + field.getName() + " must not store byte[]");
            }
        }
    }

    private static void testVerificationAdapters() {
        Set<String> guidance = new HashSet<>();
        for (FingerprintSensorTechnology technology : FingerprintSensorTechnology.values()) {
            boolean known = technology != FingerprintSensorTechnology.UNKNOWN_OR_UNDISCLOSED;
            SensorCapabilityProfile profile = SensorCapabilityProfile.builder(technology)
                    .disclosedByPlatform(known).hardwarePresent(true).hasEnrolledBiometrics(true)
                    .nativeAcquisitionMethod(known ? "driver-defined" : null).build();
            AdaptiveFingerprintEnrollmentEngine engine = new AdaptiveFingerprintEnrollmentEngine(
                    new ScriptedSubsystem(profile, Collections.emptyList(), Collections.emptyList(), false));
            AtomicInteger calls = new AtomicInteger();
            try {
                engine.beginVerification((subsystem, selected, instruction) -> {
                    assertEquals(profile, selected, "use the probed profile");
                    assertTrue(!instruction.isEmpty(), "provide placement guidance");
                    guidance.add(instruction);
                    calls.incrementAndGet();
                });
            } catch (BiometricSubsystemException e) {
                throw new AssertionError(e);
            }
            assertEquals(1, calls.get(), "one trusted prompt");
        }
        assertEquals(5, guidance.size(), "four technologies plus generic verification");
    }

    private static void testVerificationUsesEnrolledReader() {
        TrustedBiometricSubsystem scanner = new ScriptedSubsystem(
                profileFor(FingerprintSensorTechnology.OPTICAL_SURFACE, "glass", true),
                Collections.emptyList(), Collections.emptyList(), false);
        SensorCapabilityProfile enrolled = SensorCapabilityProfile.builder(FingerprintSensorTechnology.UNKNOWN_OR_UNDISCLOSED)
                .hardwarePresent(true).hasEnrolledBiometrics(true).build();
        TrustedBiometricSubsystem platform = new ScriptedSubsystem(
                enrolled, Collections.emptyList(), Collections.emptyList(), false);
        AdaptiveFingerprintEnrollmentEngine engine = new AdaptiveFingerprintEnrollmentEngine(
                Arrays.asList(scanner, platform));
        assertEquals(scanner, engine.inspectDeviceCapabilities().getSubsystem(), "enrollment provider");
        AtomicInteger prompts = new AtomicInteger();
        try {
            engine.beginVerification((subsystem, profile, hint) -> {
                assertEquals(platform, subsystem, "use the enrolled provider for verification");
                assertEquals(enrolled, profile, "pass the same provider's profile");
                prompts.incrementAndGet();
            });
        } catch (BiometricSubsystemException e) {
            throw new AssertionError(e);
        }
        assertEquals(1, prompts.get(), "one prompt on the enrolled reader");
    }

    private static void testBlockedVerification() {
        for (EnrollmentErrorCode error : Arrays.asList(EnrollmentErrorCode.LOCKOUT,
                EnrollmentErrorCode.SECURITY_UPDATE_REQUIRED, EnrollmentErrorCode.STRONG_BIOMETRIC_REQUIRED,
                EnrollmentErrorCode.BIOMETRICS_NOT_ENROLLED, EnrollmentErrorCode.HARDWARE_UNAVAILABLE)) {
            try {
                new AdaptiveFingerprintEnrollmentEngine(stubSandboxedSubsystem(true, error))
                        .beginVerification((subsystem, profile, hint) -> { throw new AssertionError("unexpected prompt"); });
                throw new AssertionError("Expected a readiness error");
            } catch (BiometricSubsystemException e) {
                assertEquals(error, e.getErrorCode(), "preserve recovery reason");
            }
        }
    }

    private static void testForeignSampleRejected() {
        EnrollmentResult result = runScriptedEnrollment(FingerprintSensorTechnology.CAPACITIVE, "contact",
                Collections.singletonList(TrustedBiometricSubsystem.AcquisitionOutcome.completedByHardware(
                        sample(1, FingerprintSensorTechnology.OPTICAL_SURFACE, EnrollmentQualityCode.GOOD, 100, 0))),
                Collections.emptyList(), true);
        assertEquals(EnrollmentErrorCode.SENSOR_COMMUNICATION_FAILED, result.getErrorCode(), "wrong sensor");
        assertEquals(0, result.getSamplesAccepted(), "never accept a foreign sample");
    }

    private static void testCapabilityProfileJsonEscaping() {
        SensorCapabilityProfile profile = SensorCapabilityProfile.builder(FingerprintSensorTechnology.OTHER)
                .nativeAcquisitionMethod("Thermal \"line\"\nsweep")
                .hardwarePresent(true)
                .disclosureNote("Path C:\\sensor")
                .build();
        String json = profile.toJsonString();
        assertTrue(json.contains("\\\"line\\\"\\nsweep"), "escaped quotes/newline");
        assertTrue(json.contains("C:\\\\sensor"), "escaped backslash");
    }

    private static EnrollmentResult runScriptedEnrollment(
            FingerprintSensorTechnology tech,
            String nativeMethod,
            List<TrustedBiometricSubsystem.AcquisitionOutcome> outcomes,
            List<TrustedBiometricSubsystem.CoverageAssessment> coverages,
            boolean confirmTrustedStorage) {
        ScriptedSubsystem sub = new ScriptedSubsystem(profileFor(tech, nativeMethod, true), outcomes, coverages, confirmTrustedStorage);
        return new AdaptiveFingerprintEnrollmentEngine(sub).enroll(new EnrollmentCancellationSignal(), null);
    }

    private static SensorCapabilityProfile profileFor(FingerprintSensorTechnology tech, String nativeMethod, boolean enrollable) {
        return SensorCapabilityProfile.builder(tech)
                .nativeAcquisitionMethod(nativeMethod)
                .hardwarePresent(true)
                .disclosedByPlatform(true)
                .exposesMultiSampleEnrollment(enrollable)
                .exposesQualityFeedback(true)
                .biometricStrength(SensorCapabilityProfile.BiometricStrength.STRONG_CLASS_3)
                .supportsHardwareBackedKey(true)
                .build();
    }

    private static SensorAcquisitionSample sample(
            int seq,
            FingerprintSensorTechnology tech,
            EnrollmentQualityCode quality,
            Integer coverage,
            Integer remaining) {
        return new SensorAcquisitionSample(seq, 1700000000000L + seq, tech, quality,
                quality.isAcceptable() ? 88 : 25, coverage, remaining,
                Collections.<String>emptyList(), "opaque-handle-" + seq, null);
    }

    private static TrustedBiometricSubsystem stubSandboxedSubsystem(boolean hardwarePresent, EnrollmentErrorCode error) {
        return new TrustedBiometricSubsystem() {
            @Override public SensorCapabilityProfile probeCapabilities() {
                return SensorCapabilityProfile.builder(FingerprintSensorTechnology.UNKNOWN_OR_UNDISCLOSED)
                        .hardwarePresent(hardwarePresent)
                        .availabilityError(error)
                        .exposesMultiSampleEnrollment(false)
                        .build();
            }
            @Override public SessionHandle beginEnrollmentSession(FingerprintSensorTechnology t, EnrollmentCancellationSignal c) throws BiometricSubsystemException {
                throw new BiometricSubsystemException(EnrollmentErrorCode.UNSUPPORTED_BY_APPLICATION_SANDBOX, "sandboxed");
            }
            @Override public AcquisitionOutcome acquireNextSample(SessionHandle s, EnrollmentCancellationSignal c) throws BiometricSubsystemException {
                throw new BiometricSubsystemException(EnrollmentErrorCode.UNSUPPORTED_BY_APPLICATION_SANDBOX, "sandboxed");
            }
            @Override public QualityAssessment evaluateSampleQuality(SessionHandle s, SensorAcquisitionSample sample) throws BiometricSubsystemException {
                throw new BiometricSubsystemException(EnrollmentErrorCode.UNSUPPORTED_BY_APPLICATION_SANDBOX, "sandboxed");
            }
            @Override public CoverageAssessment evaluateEnrollmentCoverage(SessionHandle s) throws BiometricSubsystemException {
                throw new BiometricSubsystemException(EnrollmentErrorCode.UNSUPPORTED_BY_APPLICATION_SANDBOX, "sandboxed");
            }
            @Override public EnrollmentConfirmation commitEnrollmentInTrustedEnvironment(SessionHandle s) throws BiometricSubsystemException {
                throw new BiometricSubsystemException(EnrollmentErrorCode.UNSUPPORTED_BY_APPLICATION_SANDBOX, "sandboxed");
            }
            @Override public void abortSession(SessionHandle s) {}
        };
    }

    private static final class ScriptedSubsystem implements TrustedBiometricSubsystem {
        final SensorCapabilityProfile profile;
        final Queue<AcquisitionOutcome> outcomes;
        final Queue<CoverageAssessment> coverages;
        final boolean confirmTrustedStorage;
        final AtomicInteger abortCount = new AtomicInteger(0);
        BiometricSubsystemException failOnBegin;
        EnrollmentCancellationSignal cancelOnAcquire;

        ScriptedSubsystem(
                SensorCapabilityProfile profile,
                List<AcquisitionOutcome> outcomes,
                List<CoverageAssessment> coverages,
                boolean confirmTrustedStorage) {
            this.profile = profile;
            this.outcomes = new ArrayDeque<>(outcomes);
            this.coverages = new ArrayDeque<>(coverages);
            this.confirmTrustedStorage = confirmTrustedStorage;
        }

        @Override public SensorCapabilityProfile probeCapabilities() { return profile; }

        @Override public SessionHandle beginEnrollmentSession(FingerprintSensorTechnology tech, EnrollmentCancellationSignal c)
                throws BiometricSubsystemException {
            if (failOnBegin != null) throw failOnBegin;
            return new SessionHandle("sess-1", tech);
        }

        @Override public AcquisitionOutcome acquireNextSample(SessionHandle s, EnrollmentCancellationSignal c)
                throws BiometricSubsystemException {
            if (cancelOnAcquire != null) {
                cancelOnAcquire.cancel();
                throw new BiometricSubsystemException(EnrollmentErrorCode.ENROLLMENT_INTERRUPTED, "canceled");
            }
            if (outcomes.isEmpty()) {
                throw new BiometricSubsystemException(EnrollmentErrorCode.SENSOR_COMMUNICATION_FAILED, "no more outcomes");
            }
            return outcomes.poll();
        }

        @Override public QualityAssessment evaluateSampleQuality(SessionHandle s, SensorAcquisitionSample sample) {
            return new QualityAssessment(sample.getQualityCode().isAcceptable(), sample.getQualityCode(), sample.getQualityScore0To100(), null);
        }

        @Override public CoverageAssessment evaluateEnrollmentCoverage(SessionHandle s) {
            return coverages.isEmpty()
                    ? new CoverageAssessment(true, 100, 0, Collections.<String>emptyList())
                    : coverages.poll();
        }

        @Override public EnrollmentConfirmation commitEnrollmentInTrustedEnvironment(SessionHandle s) {
            return new EnrollmentConfirmation("conf-1", confirmTrustedStorage, "TEE");
        }

        @Override public void abortSession(SessionHandle s) {
            abortCount.incrementAndGet();
        }
    }

    private static void assertEquals(Object expected, Object actual, String message) {
        if (expected == null ? actual != null : !expected.equals(actual)) {
            throw new AssertionError(message + " (expected=" + expected + ", actual=" + actual + ")");
        }
    }

    private static void assertTrue(boolean condition, String message) {
        if (!condition) {
            throw new AssertionError(message);
        }
    }
}
