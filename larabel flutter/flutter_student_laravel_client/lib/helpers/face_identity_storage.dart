import 'dart:convert';

import '../services/laravel_api_client.dart';

class FaceIdentityStorage {
  static const _maxPhotoBytes = 2 * 1024 * 1024;

  static Future<dynamic> handleAction(
    String action,
    Map<String, dynamic> data,
  ) async {
    switch (action) {
      case 'getFaceReference':
        return LaravelApiClient.instance.getJson('/api/face-reference');

      case 'saveFaceReference':
        final encodedPhoto = data['jpegBase64'];
        if (encodedPhoto is! String || encodedPhoto.isEmpty) {
          throw const FormatException('The face photo is missing.');
        }
        final photoBytes = base64Decode(encodedPhoto);
        if (photoBytes.length > _maxPhotoBytes ||
            photoBytes.length < 3 ||
            photoBytes[0] != 0xff ||
            photoBytes[1] != 0xd8 ||
            photoBytes[2] != 0xff) {
          throw const FormatException('The face photo is invalid.');
        }

        return LaravelApiClient.instance.postJson('/api/face-reference', {
          'jpegBase64': base64Encode(photoBytes),
        });

      default:
        throw ArgumentError.value(action, 'action', 'Unknown face action.');
    }
  }
}
