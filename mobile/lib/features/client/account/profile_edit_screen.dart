import 'dart:math' as math;
import 'dart:typed_data';
import 'dart:ui' as ui;

import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';
import 'package:image_picker/image_picker.dart';

import '../../../core/auth/session_provider.dart';
import '../../../core/data/marketplace_api.dart';
import '../../../core/errors/api_exception.dart';
import '../../../core/i18n/app_localizations.dart';
import '../../../core/theme/app_colors.dart';
import '../../../core/theme/app_dimens.dart';
import '../../../core/theme/app_theme.dart';
import '../../../shared/models/place_selection.dart';
import '../../../shared/models/user.dart';
import '../../../shared/widgets/app_network_image.dart';
import '../../../shared/widgets/beninfood_header.dart';
import '../../../shared/widgets/city_area_picker.dart';
import '../../../shared/widgets/feedback_widgets.dart';

/// Édition du profil des trois rôles : identité, téléphone, lieu structuré,
/// pièces justificatives et avatar.
///
/// L'avatar issu de la photo du titulaire n'est jamais écrasé une fois que
/// l'utilisateur a choisi sa propre photo (`avatar_is_custom` côté backend).
class ProfileEditScreen extends StatefulWidget {
  const ProfileEditScreen({
    super.key,
    required this.marketplace,
    required this.session,
    required this.roleContext,
    this.addressLine,
    this.imagePicker,
    this.imageCropper,
  });

  final MarketplaceApi marketplace;
  final SessionProvider session;

  /// `client`, `vendor` ou `driver` ; détermine le profil synchronisé par
  /// `PATCH /me` et la liste des pièces affichée.
  final String roleContext;

  /// Ancienne adresse libre éventuellement transmise par l'écran livreur.
  final String? addressLine;

  /// Injection pour les tests (caméra / galerie).
  final Future<XFile?> Function(ImageSource source)? imagePicker;

  /// Injection pour les tests : le recadrage `dart:ui` ne peut pas s'exécuter
  /// dans l'environnement de test headless.
  final Future<Uint8List> Function(Uint8List bytes)? imageCropper;

  @override
  State<ProfileEditScreen> createState() => _ProfileEditScreenState();
}

class _ProfileEditScreenState extends State<ProfileEditScreen> {
  static const _types = <String, List<(String type, String label)>>{
    'client': [
      ('id_card', 'Carte CIP ou biométrique'),
      ('proof_of_address', 'Justificatif de domicile'),
      ('selfie', 'Photo du titulaire'),
    ],
    'driver': [
      ('id_card', "Pièce d'identité"),
      ('driver_license', 'Permis de conduire'),
      ('vehicle_registration', 'Carte grise'),
      ('insurance', 'Assurance'),
      ('photo', 'Photo du livreur'),
    ],
    'vendor': [
      ('id_card', "Pièce d'identité"),
      ('business_registration', 'Registre de commerce'),
      ('ifu', 'IFU'),
      ('store_photo', 'Photo de la boutique'),
      ('holder_photo', 'Photo du titulaire'),
    ],
  };

  static const _holderTypes = <String, String>{
    'client': 'selfie',
    'driver': 'photo',
    'vendor': 'holder_photo',
  };

  late final TextEditingController _nameController;
  late final TextEditingController _phoneController;
  late final TextEditingController _emailController;
  late final TextEditingController _cityController;
  late final TextEditingController _areaController;
  late final TextEditingController _addressController;

  User? _fetchedUser;
  PlaceSelection? _place;
  List<_ProfileDocumentView> _documents = const [];
  bool _loading = true;
  bool _saving = false;
  bool _uploadingAvatar = false;
  String? _uploadingDocumentType;

  User? get _user => widget.session.user ?? _fetchedUser;

  List<(String type, String label)> get _documentTypes =>
      _types[widget.roleContext] ?? _types['client']!;

  String? get _holderType => _holderTypes[widget.roleContext];

  @override
  void initState() {
    super.initState();
    final user = _user;
    _nameController = TextEditingController(text: user?.name ?? '');
    _phoneController = TextEditingController(text: user?.phone ?? '');
    _emailController = TextEditingController(text: user?.email ?? '');
    _cityController = TextEditingController();
    _areaController = TextEditingController();
    _addressController = TextEditingController(text: user?.adresseTexte ?? '');
    _loadProfile();
  }

  @override
  void dispose() {
    _nameController.dispose();
    _phoneController.dispose();
    _emailController.dispose();
    _cityController.dispose();
    _areaController.dispose();
    _addressController.dispose();
    super.dispose();
  }

  Future<void> _loadProfile() async {
    setState(() => _loading = true);
    try {
      if (widget.session.user == null) {
        _fetchedUser = await widget.marketplace.me();
        _nameController.text = _fetchedUser?.name ?? '';
        _phoneController.text = _fetchedUser?.phone ?? '';
        _emailController.text = _fetchedUser?.email ?? '';
        if (_addressController.text.isEmpty) {
          _addressController.text = _fetchedUser?.adresseTexte ?? '';
        }
      }

      final status = await _fetchStatus();
      final rawProfile =
          status[widget.roleContext == 'vendor' ? 'vendor' : 'profile'];
      final profile = rawProfile is Map<String, dynamic> ? rawProfile : null;

      final rawPlace = profile?['place'];
      if (rawPlace is Map<String, dynamic>) {
        _place = PlaceSelection.fromJson(rawPlace);
        _cityController.text = _place!.displayLabel;
        _areaController.text = '';
        final complement = _place!.adresseComplement ?? '';
        if (complement.trim().isNotEmpty) {
          _addressController.text = complement;
        } else if (profile?['address'] is String) {
          _addressController.text = profile!['address'] as String;
        }
      } else {
        _cityController.text = profile?['city'] as String? ?? '';
        _areaController.text = profile?['area'] as String? ?? '';
        if (_addressController.text.isEmpty && profile?['address'] is String) {
          _addressController.text = profile!['address'] as String;
        }
      }

      final rawDocuments = status['documents'];
      final documents = rawDocuments is List
          ? rawDocuments
                .whereType<Map<String, dynamic>>()
                .map(_ProfileDocumentView.fromJson)
                .toList()
          : <_ProfileDocumentView>[];
      documents.sort((a, b) => a.label.compareTo(b.label));
      _documents = documents;
    } on ApiException catch (e) {
      if (mounted) {
        showToast(context, e.message, isError: true);
      }
    } catch (_) {
      if (mounted) {
        showToast(context, 'Impossible de charger le profil.', isError: true);
      }
    } finally {
      if (mounted) {
        setState(() => _loading = false);
      }
    }
  }

  Future<Map<String, dynamic>> _fetchStatus() {
    return switch (widget.roleContext) {
      'vendor' => widget.marketplace.vendorStatus(),
      'driver' => widget.marketplace.driverStatus(),
      _ => widget.marketplace.clientStatus(),
    };
  }

  Future<XFile?> _pickImage(ImageSource source) async {
    final picker = widget.imagePicker;
    if (picker != null) {
      return picker(source);
    }
    return ImagePicker().pickImage(
      source: source,
      maxWidth: 900,
      maxHeight: 900,
      imageQuality: 85,
    );
  }

  Future<ImageSource?> _askImageSource() {
    return showModalBottomSheet<ImageSource>(
      context: context,
      builder: (context) => SafeArea(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            ListTile(
              leading: const Icon(Icons.photo_camera_outlined),
              title: const Text('Prendre une photo'),
              onTap: () => Navigator.pop(context, ImageSource.camera),
            ),
            ListTile(
              leading: const Icon(Icons.photo_library_outlined),
              title: const Text('Choisir dans la galerie'),
              onTap: () => Navigator.pop(context, ImageSource.gallery),
            ),
          ],
        ),
      ),
    );
  }

  /// Recadrage carré central, sans dépendance supplémentaire. La compression
  /// est déjà appliquée par `ImagePicker` (max 900 px, qualité 85).
  Future<Uint8List> _cropSquare(Uint8List bytes) async {
    try {
      final codec = await ui.instantiateImageCodec(bytes);
      final frame = await codec.getNextFrame();
      final image = frame.image;
      if (image.width == image.height) {
        image.dispose();
        codec.dispose();
        return bytes;
      }
      final side = math.min(image.width, image.height);
      final left = (image.width - side) / 2;
      final top = (image.height - side) / 2;
      final recorder = ui.PictureRecorder();
      final canvas = Canvas(recorder);
      canvas.drawImageRect(
        image,
        Rect.fromLTWH(
          left.toDouble(),
          top.toDouble(),
          side.toDouble(),
          side.toDouble(),
        ),
        Rect.fromLTWH(0, 0, side.toDouble(), side.toDouble()),
        Paint(),
      );
      final picture = recorder.endRecording();
      final cropped = await picture.toImage(side, side);
      final byteData = await cropped.toByteData(format: ui.ImageByteFormat.png);
      image.dispose();
      cropped.dispose();
      picture.dispose();
      codec.dispose();
      if (byteData != null) {
        return Uint8List.sublistView(byteData);
      }
    } catch (_) {
      // Image déjà carrée ou codec indisponible : on conserve l'original.
    }
    return bytes;
  }

  Future<bool?> _confirmImage(Uint8List bytes, String title) {
    return showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text(title),
        content: ClipRRect(
          borderRadius: BorderRadius.circular(AppDimens.radiusLg),
          child: Image.memory(bytes, height: 220, fit: BoxFit.cover),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: Text(context.tr('Annuler')),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(context, true),
            child: Text(context.tr('Utiliser')),
          ),
        ],
      ),
    );
  }

  Future<void> _pickAvatar() async {
    final source = await _askImageSource();
    if (source == null) {
      return;
    }
    final picked = await _pickImage(source);
    if (picked == null) {
      return;
    }
    final cropper = widget.imageCropper ?? _cropSquare;
    final bytes = await cropper(await picked.readAsBytes());
    if (!mounted || await _confirmImage(bytes, 'Photo de profil') != true) {
      return;
    }

    setState(() => _uploadingAvatar = true);
    try {
      final updated = await widget.marketplace.uploadAvatar(
        bytes,
        fileName: 'avatar.png',
      );
      _fetchedUser = updated;
      await widget.session.refreshProfile();
      if (mounted) {
        showToast(context, 'Photo de profil mise à jour');
      }
    } on ApiException catch (e) {
      if (mounted) {
        showToast(context, e.message, isError: true);
      }
    } catch (e) {
      if (mounted) {
        showToast(context, 'Impossible d’envoyer la photo : $e', isError: true);
      }
    } finally {
      if (mounted) {
        setState(() => _uploadingAvatar = false);
      }
    }
  }

  Future<void> _replaceDocument(_ProfileDocumentView document) async {
    final source = await _askImageSource();
    if (source == null) {
      return;
    }
    final picked = await _pickImage(source);
    if (picked == null) {
      return;
    }
    final cropper = widget.imageCropper ?? _cropSquare;
    final bytes = await cropper(await picked.readAsBytes());
    if (!mounted || await _confirmImage(bytes, document.label) != true) {
      return;
    }

    setState(() => _uploadingDocumentType = document.type);
    try {
      await _uploadDocument(document.type, bytes);
      await _loadProfile();
      await widget.session.refreshProfile();
      if (mounted) {
        showToast(context, 'Pièce envoyée — en attente de vérification');
      }
    } on ApiException catch (e) {
      if (mounted) {
        showToast(context, e.message, isError: true);
      }
    } finally {
      if (mounted) {
        setState(() => _uploadingDocumentType = null);
      }
    }
  }

  Future<void> _uploadDocument(String type, List<int> bytes) {
    final fileName = '$type.png';
    return switch (widget.roleContext) {
      'vendor' => widget.marketplace.uploadVendorDocument(
        type,
        bytes,
        fileName: fileName,
      ),
      'driver' => widget.marketplace.uploadDriverDocument(
        type,
        bytes,
        fileName: fileName,
      ),
      _ => widget.marketplace.uploadClientDocument(
        type,
        bytes,
        fileName: fileName,
      ),
    };
  }

  Future<void> _save() async {
    setState(() => _saving = true);
    try {
      final complement = _addressController.text.trim();
      await widget.marketplace.updateMe(
        name: _nameController.text.trim(),
        phone: _phoneController.text.trim(),
        email: _emailController.text.trim(),
        roleContext: widget.roleContext,
        adresseTexte: complement,
        place: _place?.copyWith(adresseComplement: complement),
      );
      await widget.session.refreshProfile();
      if (!mounted) {
        return;
      }
      showToast(context, 'Profil mis à jour');
      context.pop();
    } on ApiException catch (e) {
      if (mounted) {
        showToast(context, e.message, isError: true);
      }
    } finally {
      if (mounted) {
        setState(() => _saving = false);
      }
    }
  }

  void _onPlaceChanged(PlaceSelection? place) {
    setState(() => _place = place);
  }

  @override
  Widget build(BuildContext context) {
    final initials = _initials((_user?.name ?? 'Utilisateur').trim());

    return Scaffold(
      backgroundColor: AppColors.background,
      body: Column(
        children: [
          BeninfoodAppBar(
            onMenu: () {
              if (context.canPop()) {
                context.pop();
              } else {
                context.go('/${widget.roleContext}');
              }
            },
            api: widget.marketplace,
          ),
          Expanded(
            child: _loading
                ? const Center(child: CircularProgressIndicator())
                : _buildBody(initials),
          ),
        ],
      ),
    );
  }

  Widget _buildBody(String initials) {
    final user = _user;
    return ListView(
      key: const Key('profile-scroll'),
      padding: const EdgeInsets.all(AppDimens.pagePadding),
      children: [
        _buildAvatar(initials),
        const SizedBox(height: 8),
        Center(
          child: TextButton.icon(
            onPressed: _uploadingAvatar ? null : _pickAvatar,
            icon: const Icon(Icons.photo_camera_outlined, size: 18),
            label: Text(context.tr('Changer la photo')),
          ),
        ),
        const SizedBox(height: AppDimens.lg),
        TextField(
          controller: _nameController,
          textCapitalization: TextCapitalization.words,
          decoration: InputDecoration(
            labelText: context.tr('Nom complet'),
            prefixIcon: const Icon(Icons.person_outline),
          ),
        ),
        const SizedBox(height: AppDimens.lg),
        TextField(
          controller: _phoneController,
          keyboardType: TextInputType.phone,
          decoration: InputDecoration(
            labelText: context.tr('Téléphone'),
            prefixIcon: const Icon(Icons.call_outlined),
          ),
        ),
        const SizedBox(height: 8),
        Text(
          'Ce numéro est utilisé pour la connexion et les notifications SMS.',
          style: TextStyle(fontSize: 12, color: AppColors.textSecondary),
        ),
        const SizedBox(height: AppDimens.lg),
        TextField(
          controller: _emailController,
          keyboardType: TextInputType.emailAddress,
          decoration: InputDecoration(
            labelText: context.tr('E-mail'),
            prefixIcon: const Icon(Icons.mail_outline),
          ),
        ),
        const SizedBox(height: AppDimens.lg),
        _sectionTitle(
          context.tr('Lieu structuré'),
          Icons.location_city_outlined,
        ),
        const SizedBox(height: AppDimens.sm),
        CityAreaPickerField(
          marketplace: widget.marketplace,
          cityController: _cityController,
          areaController: _areaController,
          addressController: _addressController,
          initialPlace: _place,
          onPlaceChanged: _onPlaceChanged,
        ),
        const SizedBox(height: AppDimens.lg),
        TextField(
          controller: _addressController,
          decoration: InputDecoration(
            labelText: context.tr('Complément d’adresse'),
            prefixIcon: const Icon(Icons.home_outlined),
          ),
        ),
        if (widget.addressLine != null &&
            widget.addressLine!.trim().isNotEmpty &&
            _addressController.text.trim().isEmpty) ...[
          const SizedBox(height: 8),
          Text(
            widget.addressLine!.trim(),
            style: TextStyle(color: AppColors.textSecondary),
          ),
        ],
        const SizedBox(height: AppDimens.xl),
        _sectionTitle(
          context.tr('Pièces justificatives'),
          Icons.badge_outlined,
        ),
        const SizedBox(height: AppDimens.sm),
        Text(
          'Une pièce remplacée repasse en attente de vérification.',
          style: TextStyle(fontSize: 12, color: AppColors.textSecondary),
        ),
        const SizedBox(height: AppDimens.sm),
        ..._documentTypes.map(
          (entry) => _buildDocumentCard(
            _ProfileDocumentView(
              type: entry.$1,
              label: entry.$2,
              status: _documents
                  .where((document) => document.type == entry.$1)
                  .map((document) => document.status)
                  .firstWhere((_) => true, orElse: () => null),
              reason: _documents
                  .where((document) => document.type == entry.$1)
                  .map((document) => document.reason)
                  .firstWhere((_) => true, orElse: () => null),
              url: _documents
                  .where((document) => document.type == entry.$1)
                  .map((document) => document.url)
                  .firstWhere((_) => true, orElse: () => null),
              fileName: _documents
                  .where((document) => document.type == entry.$1)
                  .map((document) => document.fileName)
                  .firstWhere((_) => true, orElse: () => null),
            ),
          ),
        ),
        if (user != null && user.avatarUrl == null) ...[
          const SizedBox(height: AppDimens.sm),
          Text(
            'L’avatar est généré depuis la photo du titulaire '
            '(${_holderType ?? 'selfie'}).',
            style: TextStyle(fontSize: 12, color: AppColors.textSecondary),
          ),
        ],
        const SizedBox(height: AppDimens.xl),
        FilledButton(
          onPressed: _saving ? null : _save,
          child: _saving
              ? const SizedBox(
                  width: 20,
                  height: 20,
                  child: CircularProgressIndicator(strokeWidth: 2.5),
                )
              : Text(context.tr('Enregistrer')),
        ),
        const SizedBox(height: AppDimens.lg),
      ],
    );
  }

  Widget _buildAvatar(String initials) {
    final url = _user?.avatarUrl;
    return Center(
      child: Stack(
        clipBehavior: Clip.none,
        children: [
          Container(
            width: 96,
            height: 96,
            decoration: const BoxDecoration(
              color: AppColors.greenLight,
              shape: BoxShape.circle,
            ),
            alignment: Alignment.center,
            child: url != null && url.isNotEmpty
                ? ClipOval(
                    child: Image.network(
                      resolveMediaUrl(url) ?? url,
                      width: 96,
                      height: 96,
                      fit: BoxFit.cover,
                      errorBuilder: (_, _, _) => Text(
                        initials,
                        style: const TextStyle(
                          color: AppColors.green,
                          fontSize: 28,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                    ),
                  )
                : Text(
                    initials,
                    style: const TextStyle(
                      color: AppColors.green,
                      fontSize: 28,
                      fontWeight: FontWeight.w800,
                    ),
                  ),
          ),
          if (_uploadingAvatar)
            Positioned.fill(
              child: Container(
                decoration: const BoxDecoration(
                  color: Colors.black38,
                  shape: BoxShape.circle,
                ),
                child: const Center(
                  child: SizedBox(
                    width: 24,
                    height: 24,
                    child: CircularProgressIndicator(
                      strokeWidth: 2.5,
                      color: AppColors.surface,
                    ),
                  ),
                ),
              ),
            ),
        ],
      ),
    );
  }

  Widget _sectionTitle(String title, IconData icon) {
    return Row(
      children: [
        Icon(icon, size: 20, color: AppColors.green),
        const SizedBox(width: AppDimens.sm),
        Text(
          title,
          style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w800),
        ),
      ],
    );
  }

  Widget _buildDocumentCard(_ProfileDocumentView document) {
    final uploading = _uploadingDocumentType == document.type;
    return Padding(
      padding: const EdgeInsets.only(bottom: AppDimens.sm),
      child: DecoratedBox(
        decoration: BoxDecoration(
          borderRadius: BorderRadius.circular(AppDimens.radiusLg),
          boxShadow: AppTheme.softShadow(),
        ),
        child: Material(
          color: AppColors.surface,
          borderRadius: BorderRadius.circular(AppDimens.radiusLg),
          child: Padding(
            padding: const EdgeInsets.all(AppDimens.md),
            child: Row(
              children: [
                _DocumentPreview(
                  marketplace: widget.marketplace,
                  document: document,
                ),
                const SizedBox(width: AppDimens.sm),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        document.label,
                        style: const TextStyle(fontWeight: FontWeight.w700),
                      ),
                      const SizedBox(height: 4),
                      _StatusChip(status: document.status),
                      if (document.reason != null &&
                          document.reason!.trim().isNotEmpty)
                        Padding(
                          padding: const EdgeInsets.only(top: 4),
                          child: Text(
                            document.reason!,
                            style: TextStyle(
                              fontSize: 12,
                              color: AppColors.red,
                            ),
                          ),
                        ),
                      if (document.type == _holderType)
                        Padding(
                          padding: const EdgeInsets.only(top: 4),
                          child: Text(
                            'Alimente votre avatar public',
                            style: TextStyle(
                              fontSize: 11,
                              color: AppColors.textSecondary,
                            ),
                          ),
                        ),
                    ],
                  ),
                ),
                TextButton.icon(
                  onPressed: uploading
                      ? null
                      : () => _replaceDocument(document),
                  icon: uploading
                      ? const SizedBox(
                          width: 14,
                          height: 14,
                          child: CircularProgressIndicator(strokeWidth: 2),
                        )
                      : const Icon(Icons.edit_outlined, size: 16),
                  label: Text(context.tr('Modifier')),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }

  static String _initials(String name) {
    final parts = name.trim().split(RegExp(r'\s+'));
    final first = parts.isNotEmpty && parts.first.isNotEmpty
        ? parts.first[0]
        : '';
    final last = parts.length > 1 && parts.last.isNotEmpty ? parts.last[0] : '';
    return (first + last).toUpperCase();
  }
}

/// Une pièce est affichée à partir des octets de son URL signée : `Image.network`
/// n'envoie pas le token Sanctum et serait refusé par le backend.
class _DocumentPreview extends StatelessWidget {
  const _DocumentPreview({required this.marketplace, required this.document});

  final MarketplaceApi marketplace;
  final _ProfileDocumentView document;

  @override
  Widget build(BuildContext context) {
    final url = document.url;
    final isImage = _isImage(document.fileName ?? url ?? '');
    if (url == null || url.isEmpty || !isImage) {
      return Container(
        width: 48,
        height: 48,
        decoration: BoxDecoration(
          color: AppColors.orangeLight,
          borderRadius: BorderRadius.circular(AppDimens.radiusMd),
        ),
        child: const Icon(Icons.description_outlined, color: AppColors.orange),
      );
    }

    return FutureBuilder<Uint8List>(
      future: marketplace.documentBytes(url),
      builder: (context, snapshot) {
        if (snapshot.hasData) {
          return ClipRRect(
            borderRadius: BorderRadius.circular(AppDimens.radiusMd),
            child: Image.memory(
              snapshot.data!,
              width: 48,
              height: 48,
              fit: BoxFit.cover,
            ),
          );
        }
        return Container(
          width: 48,
          height: 48,
          decoration: BoxDecoration(
            color: AppColors.greenLight,
            borderRadius: BorderRadius.circular(AppDimens.radiusMd),
          ),
          child: snapshot.hasError
              ? const Icon(Icons.broken_image_outlined, color: AppColors.green)
              : const Center(
                  child: SizedBox(
                    width: 18,
                    height: 18,
                    child: CircularProgressIndicator(strokeWidth: 2),
                  ),
                ),
        );
      },
    );
  }

  static bool _isImage(String source) {
    final path = Uri.tryParse(source)?.path ?? source;
    final lower = path.toLowerCase();
    return lower.endsWith('.png') ||
        lower.endsWith('.jpg') ||
        lower.endsWith('.jpeg') ||
        lower.endsWith('.webp');
  }
}

class _ProfileDocumentView {
  const _ProfileDocumentView({
    required this.type,
    required this.label,
    this.status,
    this.reason,
    this.url,
    this.fileName,
  });

  final String type;
  final String label;
  final String? status;
  final String? reason;
  final String? url;
  final String? fileName;

  factory _ProfileDocumentView.fromJson(Map<String, dynamic> json) =>
      _ProfileDocumentView(
        type: json['type'] as String? ?? '',
        label: json['type'] as String? ?? '',
        status: json['status'] as String?,
        reason: json['reason'] as String?,
        url: json['url'] as String?,
        fileName: json['file_name'] as String?,
      );
}

class _StatusChip extends StatelessWidget {
  const _StatusChip({required this.status});

  final String? status;

  @override
  Widget build(BuildContext context) {
    final (label, color) = switch (status) {
      'valid' => ('Validé', AppColors.success),
      'invalid' || 'rejected' => ('Rejeté', AppColors.red),
      'submitted' => ('En vérification', AppColors.orange),
      _ => ('Non fourni', AppColors.textSecondary),
    };
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
      decoration: BoxDecoration(
        color: color.withValues(alpha: 0.12),
        borderRadius: BorderRadius.circular(AppDimens.radiusPill),
      ),
      child: Text(
        context.tr(label),
        style: TextStyle(
          fontSize: 11,
          fontWeight: FontWeight.w800,
          color: color,
        ),
      ),
    );
  }
}
