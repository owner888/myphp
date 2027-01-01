package com.owner888.myphp;

import android.content.Context;
import android.content.pm.PackageManager;
import android.security.keystore.KeyGenParameterSpec;
import android.security.keystore.KeyProperties;
import android.security.keystore.StrongBoxUnavailableException;
import java.security.GeneralSecurityException;
import java.security.Key;
import java.security.KeyStore;
import java.util.Base64;
import javax.crypto.Cipher;
import javax.crypto.KeyGenerator;
import javax.crypto.SecretKey;
import javax.crypto.spec.GCMParameterSpec;

/** JNI boundary: only Base64 data crosses it, never the AndroidKeyStore key. */
public final class PhoneSecrets {
    private static final String PROVIDER = "AndroidKeyStore";
    private static final String PREFIX = "myphp.secrets.v1";
    private static final int IV_BYTES = 12;
    private static final int TAG_BITS = 128;

    private PhoneSecrets() {}

    public static String directory(Context context) {
        return context.getNoBackupFilesDir().getAbsolutePath();
    }

    private static SecretKey generate(String alias, boolean strongBox) throws GeneralSecurityException {
        KeyGenerator generator = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, PROVIDER);
        generator.init(new KeyGenParameterSpec.Builder(alias,
                KeyProperties.PURPOSE_ENCRYPT | KeyProperties.PURPOSE_DECRYPT)
                .setKeySize(256)
                .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
                .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
                .setIsStrongBoxBacked(strongBox)
                .build());
        return generator.generateKey();
    }

    private static SecretKey key(Context context, String alias, boolean create) throws Exception {
        KeyStore store = KeyStore.getInstance(PROVIDER);
        store.load(null);
        Key key = store.getKey(alias, null);
        if (key instanceof SecretKey) return (SecretKey) key;
        if (!create || store.containsAlias(alias)) throw new GeneralSecurityException();
        if (context.getPackageManager().hasSystemFeature(PackageManager.FEATURE_STRONGBOX_KEYSTORE)) {
            try {
                return generate(alias, true);
            } catch (StrongBoxUnavailableException unavailable) {
                // The device cannot provide StrongBox AES. Still require AndroidKeyStore.
            }
        }
        return generate(alias, false);
    }

    public static String transform(Context context, String scope, String input, boolean encrypt, boolean create) {
        try {
            return crypt(key(context, PREFIX + "." + scope, encrypt && create), input, encrypt);
        } catch (Exception failure) {
            // Do not pass provider exceptions, aliases or payloads to application logs.
            return null;
        }
    }

    // Wire format: provider-generated IV followed by ciphertext and its authentication tag.
    static String crypt(SecretKey key, String input, boolean encrypt) throws GeneralSecurityException {
        Cipher cipher = Cipher.getInstance("AES/GCM/NoPadding");
        byte[] bytes = Base64.getDecoder().decode(input);
        byte[] output;
        if (encrypt) {
            cipher.init(Cipher.ENCRYPT_MODE, key);
            byte[] iv = cipher.getIV();
            if (iv.length != IV_BYTES) throw new GeneralSecurityException();
            byte[] sealed = cipher.doFinal(bytes);
            output = new byte[iv.length + sealed.length];
            System.arraycopy(iv, 0, output, 0, iv.length);
            System.arraycopy(sealed, 0, output, iv.length, sealed.length);
        } else {
            if (bytes.length < IV_BYTES + TAG_BITS / 8) throw new GeneralSecurityException();
            cipher.init(Cipher.DECRYPT_MODE, key, new GCMParameterSpec(TAG_BITS, bytes, 0, IV_BYTES));
            output = cipher.doFinal(bytes, IV_BYTES, bytes.length - IV_BYTES);
        }
        return Base64.getEncoder().encodeToString(output);
    }
}
