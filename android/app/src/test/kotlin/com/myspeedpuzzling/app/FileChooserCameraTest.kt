package com.myspeedpuzzling.app

import org.junit.Assert.assertEquals
import org.junit.Assert.assertFalse
import org.junit.Assert.assertTrue
import org.junit.Test

class FileChooserCameraTest {
    @Test
    fun takePhotoOpensTheCameraAtOnceOnceAllowed() {
        // The add form's "Take photo" tile: accept="image/*" capture="environment"
        assertEquals(FileChooserStep.CAMERA, FileChooserCamera.firstStep(listOf("image/*"), capture = true, cameraGranted = true))
        assertEquals(FileChooserStep.ASK_CAMERA_PERMISSION, FileChooserCamera.firstStep(listOf("image/*"), capture = true, cameraGranted = false))
        assertEquals(FileChooserStep.CAMERA, FileChooserCamera.afterAsking(listOf("image/*"), capture = true, granted = true))
        // Refused: the photos can still be picked - a picker without the dead Camera entry
        assertEquals(FileChooserStep.PICKER_WITHOUT_CAMERA, FileChooserCamera.afterAsking(listOf("image/*"), capture = true, granted = false))
    }

    @Test
    fun aPickerWithTheCameraAsksForThePermissionFirst() {
        // Hotwire puts its Camera into the chooser for an image input - Android refuses it until CAMERA is granted
        assertEquals(FileChooserStep.ASK_CAMERA_PERMISSION, FileChooserCamera.firstStep(listOf("image/*"), capture = false, cameraGranted = false))
        assertEquals(FileChooserStep.PICKER, FileChooserCamera.firstStep(listOf("image/*"), capture = false, cameraGranted = true))
        assertEquals(FileChooserStep.PICKER, FileChooserCamera.afterAsking(listOf("image/*"), capture = false, granted = true))
        assertEquals(FileChooserStep.PICKER_WITHOUT_CAMERA, FileChooserCamera.afterAsking(listOf("image/*"), capture = false, granted = false))
        assertEquals(FileChooserStep.ASK_CAMERA_PERMISSION, FileChooserCamera.firstStep(listOf("image/png", "image/jpeg"), capture = false, cameraGranted = false))
    }

    @Test
    fun aPickerWithoutTheCameraIsLeftToHotwire() {
        // The add form's gallery tile in the app: no accept (the WebView sends one empty type)
        assertEquals(FileChooserStep.PICKER, FileChooserCamera.firstStep(listOf(""), capture = false, cameraGranted = false))
        assertEquals(FileChooserStep.PICKER, FileChooserCamera.firstStep(emptyList(), capture = false, cameraGranted = false))
        assertEquals(FileChooserStep.PICKER, FileChooserCamera.firstStep(listOf("application/pdf"), capture = false, cameraGranted = false))
        assertEquals(FileChooserStep.PICKER, FileChooserCamera.firstStep(listOf(".csv", "text/csv"), capture = true, cameraGranted = false))
    }

    @Test
    fun onlyAnImageOnlyInputWithCaptureTakesAPhotoDirectly() {
        assertTrue(FileChooserCamera.takesPhotoDirectly(listOf("image/*"), capture = true))
        assertTrue(FileChooserCamera.takesPhotoDirectly(listOf(" Image/JPEG ", "image/png"), capture = true))
        assertFalse(FileChooserCamera.takesPhotoDirectly(listOf("image/*"), capture = false))
        assertFalse(FileChooserCamera.takesPhotoDirectly(listOf("image/*", "video/*"), capture = true))
        assertFalse(FileChooserCamera.takesPhotoDirectly(listOf(""), capture = true))
    }

    @Test
    fun thePickersCameraRuleIsHotwires() {
        assertTrue(FileChooserCamera.pickerOffersCamera(listOf("image/*"), capture = false))
        assertTrue(FileChooserCamera.pickerOffersCamera(listOf("image/png", "image/jpg"), capture = false))
        // `capture` with nothing accepted: Hotwire offers its camera too
        assertTrue(FileChooserCamera.pickerOffersCamera(listOf(""), capture = true))
        assertFalse(FileChooserCamera.pickerOffersCamera(listOf(""), capture = false))
        // Only the first type counts for image/* (Hotwire's defaultAcceptType)
        assertFalse(FileChooserCamera.pickerOffersCamera(listOf("image/png", "image/*"), capture = false))
        // The picker without the camera (PickerWithoutCamera): every file, no capture
        assertFalse(FileChooserCamera.pickerOffersCamera(listOf("*/*"), capture = false))
    }

    @Test
    fun onlyTheAppsOwnSiteGetsTheCamera() {
        val base = "https://myspeedpuzzling.com"
        assertTrue(FileChooserCamera.isOwnPage("https://myspeedpuzzling.com/en/puzzle-add", base))
        assertTrue(FileChooserCamera.isOwnPage("https://MySpeedPuzzling.com/cs/edit-time/1", base))
        assertFalse(FileChooserCamera.isOwnPage("https://myspeedpuzzling.com.evil.example/en/puzzle-add", base))
        assertFalse(FileChooserCamera.isOwnPage("http://myspeedpuzzling.com/en/puzzle-add", base))
        assertFalse(FileChooserCamera.isOwnPage("https://myspeedpuzzling.com:8443/en/puzzle-add", base))
        // The default port written out is the same origin
        assertTrue(FileChooserCamera.isOwnPage("https://myspeedpuzzling.com:443/en/puzzle-add", base))
        assertTrue(FileChooserCamera.isOwnPage("https://myspeedpuzzling.com/en/puzzle-add", "https://myspeedpuzzling.com:443"))
        assertFalse(FileChooserCamera.isOwnPage("https://sandbox.myspeedpuzzling.com/en/puzzle-add", base))
        assertFalse(FileChooserCamera.isOwnPage(null, base))
        assertFalse(FileChooserCamera.isOwnPage("not a url", base))
        // A debug build pointed at a dev server
        assertTrue(FileChooserCamera.isOwnPage("http://10.0.2.2:8080/en/puzzle-add", "http://10.0.2.2:8080"))
    }

    @Test
    fun refusedTheCameraAnImageInputStillShowsEveryPhoto() {
        // Every image, no Camera entry (Hotwire looks only at the first type for image/*)
        assertEquals(listOf("image/png", "image/*"), FileChooserCamera.typesWithoutCamera(listOf("image/*")))
        assertEquals(listOf("image/png", "image/*"), FileChooserCamera.typesWithoutCamera(listOf("image/jpeg", "image/heic")))
        assertFalse(FileChooserCamera.pickerOffersCamera(FileChooserCamera.typesWithoutCamera(listOf("image/*")), capture = false))
        // Other inputs keep their types - unless a JPEG among them would still bring the camera
        assertEquals(listOf("application/pdf", ".csv"), FileChooserCamera.typesWithoutCamera(listOf("application/pdf", ".csv")))
        assertEquals(listOf("*/*"), FileChooserCamera.typesWithoutCamera(listOf("application/pdf", "image/jpeg")))
        assertEquals(listOf("*/*"), FileChooserCamera.typesWithoutCamera(listOf("")))
        assertFalse(FileChooserCamera.pickerOffersCamera(FileChooserCamera.typesWithoutCamera(listOf("application/pdf", "image/jpeg")), capture = false))
    }
}
