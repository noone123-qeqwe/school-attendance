package com.school.attendance.biometrics;

import android.app.Activity;
import android.os.Bundle;
import android.view.Gravity;
import android.view.WindowManager;
import android.widget.TextView;

/** Foreground surface for opt-in instrumentation tests. Not included in release APKs. */
public final class FingerprintTestActivity extends Activity {
    @Override protected void onCreate(Bundle state) {
        super.onCreate(state);
        getWindow().addFlags(WindowManager.LayoutParams.FLAG_KEEP_SCREEN_ON);
        TextView instruction = new TextView(this);
        instruction.setGravity(Gravity.CENTER);
        instruction.setTextSize(20);
        instruction.setText("Fingerprint test\nTouch the enrolled fingerprint sensor to authorize the test key.");
        setContentView(instruction);
    }
}
